<?php

namespace App\Services\PushinPay;

use App\Gateways\GatewayRegistry;
use App\Gateways\PushinPay\PushinPayDriver;
use App\Models\MedDispute;
use App\Models\Order;
use App\Services\Med\MedPolicyService;
use App\Services\MedEmailNotifications;
use App\Services\PlatformOrderAdminService;
use App\Support\GatewayPaymentCredentials;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * MED Pix PushinPay (webhook med_created) → MedDispute + retenção na carteira.
 *
 * A PushinPay avisa a abertura com event=med_created. A resposta da infração
 * é POST /api/infractions/{id}/med.
 */
class PushinPayMedService
{
    public const REMOTE_ID_PREFIX = 'pushinpay:';

    public function __construct(
        protected MedPolicyService $policy,
        protected MedEmailNotifications $notifications,
    ) {}

    public static function isPushinPayDispute(MedDispute $dispute): bool
    {
        $meta = is_array($dispute->metadata) ? $dispute->metadata : [];
        if (($meta['provider'] ?? null) === 'pushinpay') {
            return true;
        }

        $id = trim((string) ($dispute->cajupay_dispute_id ?? ''));

        return str_starts_with($id, self::REMOTE_ID_PREFIX);
    }

    public static function remoteIdFromDispute(MedDispute $dispute): string
    {
        $id = trim((string) ($dispute->cajupay_dispute_id ?? ''));
        if (str_starts_with($id, self::REMOTE_ID_PREFIX)) {
            return substr($id, strlen(self::REMOTE_ID_PREFIX));
        }

        $meta = is_array($dispute->metadata) ? $dispute->metadata : [];

        return trim((string) ($meta['pushinpay_infraction_id'] ?? ''));
    }

    public function findOrder(string $transactionId, string $endToEndId = ''): ?Order
    {
        $transactionId = trim($transactionId);
        $endToEndId = trim($endToEndId);
        if ($transactionId === '') {
            return null;
        }

        $order = Order::query()
            ->where('gateway', 'pushinpay')
            ->whereRaw('lower(gateway_id) = ?', [strtolower($transactionId)])
            ->first();
        if ($order !== null || $endToEndId === '') {
            return $order;
        }

        return Order::query()
            ->where('gateway', 'pushinpay')
            ->where(function ($query) use ($endToEndId) {
                $query->where('metadata->end_to_end_id', $endToEndId)
                    ->orWhere('metadata->endToEndId', $endToEndId);
            })
            ->latest('id')
            ->first();
    }

    /**
     * Aceite manual: só abre o MED depois de a Pushin Pay confirmar a infração.
     *
     * @param  array<string, mixed>  $payload
     */
    public function acceptAfterRemoteConfirm(array $payload): MedDispute
    {
        $transactionId = trim((string) ($payload['transaction_id'] ?? ''));
        $infractionId = trim((string) ($payload['infraction_id'] ?? ''));
        if ($transactionId === '' || $infractionId === '') {
            throw new \InvalidArgumentException('transaction_id e infraction_id são obrigatórios.');
        }

        $order = $this->findOrder($transactionId, trim((string) ($payload['end_to_end_id'] ?? '')));
        if ($order === null) {
            throw new \InvalidArgumentException('Pedido Pushin Pay não encontrado para este MED.');
        }

        $credentials = GatewayPaymentCredentials::resolve((int) $order->tenant_id, 'pushinpay', $order);
        if ($credentials === null) {
            throw new \RuntimeException('Pushin Pay não configurada na plataforma.');
        }

        $driver = GatewayRegistry::driver('pushinpay');
        if (! $driver instanceof PushinPayDriver) {
            throw new \RuntimeException('Driver Pushin Pay indisponível.');
        }

        $remote = $driver->findInfraction($credentials, $infractionId, $transactionId);
        if ($remote === null) {
            throw new \RuntimeException('A Pushin Pay não confirmou esta infração. O MED não foi aceito.');
        }

        $merged = $payload;
        $merged['infraction_id'] = $infractionId;
        $merged['transaction_id'] = $transactionId;
        if (trim((string) ($merged['description'] ?? '')) === '') {
            $merged['description'] = (string) ($remote['description'] ?? $remote['manual_description'] ?? '');
        }
        if (trim((string) ($merged['end_to_end_id'] ?? '')) === '' && isset($remote['transaction']) && is_array($remote['transaction'])) {
            $merged['end_to_end_id'] = (string) ($remote['transaction']['end_to_end_id'] ?? '');
        }
        if (! isset($merged['value']) || trim((string) $merged['value']) === '') {
            $merged['value'] = $remote['transaction']['value'] ?? $remote['value'] ?? null;
        }
        $merged['manual_accept'] = true;
        $merged['remote_infraction'] = [
            'id' => $remote['id'] ?? $infractionId,
            'status' => $remote['status'] ?? null,
            'status_text' => $remote['status_text'] ?? null,
        ];

        return $this->syncOpened($order, $merged);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function syncOpened(Order $order, array $payload): MedDispute
    {
        $infractionId = trim((string) ($payload['infraction_id'] ?? ''));
        if ($infractionId === '') {
            throw new \InvalidArgumentException('infraction_id ausente no webhook PushinPay.');
        }

        $remoteKey = self::REMOTE_ID_PREFIX.$infractionId;
        $existing = MedDispute::query()->where('cajupay_dispute_id', $remoteKey)->first();
        if ($existing !== null && ! $existing->isOpen()) {
            $meta = is_array($existing->metadata) ? $existing->metadata : [];
            $meta['last_sync'] = $payload;
            $existing->update(['metadata' => $meta]);

            return $existing->fresh();
        }

        $responsibleParty = $this->policy->responsiblePartyForOrder($order);
        $status = $existing?->keepDefenseStatus(MedDispute::STATUS_OPEN) ?? MedDispute::STATUS_OPEN;

        $created = $existing === null;
        $reason = trim((string) ($payload['description'] ?? ''));
        $e2e = trim((string) ($payload['end_to_end_id'] ?? ''));

        $dispute = MedDispute::query()->updateOrCreate(
            ['cajupay_dispute_id' => $remoteKey],
            [
                'order_id' => $order->id,
                'tenant_id' => (int) $order->tenant_id,
                'responsible_party' => $responsibleParty,
                'cajupay_payment_id' => trim((string) ($order->gateway_id ?? '')),
                'status' => $status,
                'outcome' => null,
                'amount_cents' => $this->amountCents($payload, $order),
                'currency' => 'BRL',
                'txid' => $e2e !== '' ? $e2e : null,
                'reason' => $reason !== '' ? $reason : null,
                'reason_code' => 'MED',
                'opened_at' => $existing?->opened_at ?? $this->openedAt($payload),
                'metadata' => MedDispute::withSellerDefense($existing, [
                    'provider' => 'pushinpay',
                    'pushinpay_infraction_id' => $infractionId,
                    'pushinpay_transaction_id' => trim((string) ($payload['transaction_id'] ?? '')),
                    'status_transaction' => (string) ($payload['status_transaction'] ?? ''),
                    'automatic_defense_enabled' => (string) ($payload['automatic_defense_enabled'] ?? ''),
                    'automatic_defense_sent' => (string) ($payload['automatic_defense_sent'] ?? ''),
                    'webhook' => $payload,
                ]),
            ]
        );

        if ($this->policy->shouldHoldTenantBalance($dispute) && ! in_array($order->fresh()->status, ['disputed'], true)) {
            try {
                PlatformOrderAdminService::markDisputed($order->fresh());
            } catch (\InvalidArgumentException $e) {
                Log::info('PushinPayMed: pedido não elegível para retenção', [
                    'order_id' => $order->id,
                    'status' => $order->status,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($created) {
            $this->notifications->medOpened($dispute->fresh());
        }

        return $dispute->fresh();
    }

    public function submitDefense(MedDispute $dispute, string $text): MedDispute
    {
        if (! $dispute->isOpen()) {
            throw new \InvalidArgumentException('Esta disputa não está aberta para defesa.');
        }

        $text = trim($text);
        if ($text === '') {
            throw new \InvalidArgumentException('Informe o texto da defesa.');
        }

        $infractionId = self::remoteIdFromDispute($dispute);
        if ($infractionId === '') {
            throw new \InvalidArgumentException('Infração PushinPay sem identificador remoto.');
        }

        $dispute->loadMissing('order');
        $credentials = GatewayPaymentCredentials::resolve(
            (int) $dispute->tenant_id,
            'pushinpay',
            $dispute->order
        );
        if ($credentials === null) {
            throw new \RuntimeException('Pushin Pay não configurada na plataforma.');
        }

        $driver = GatewayRegistry::driver('pushinpay');
        if (! $driver instanceof PushinPayDriver) {
            throw new \RuntimeException('Driver Pushin Pay indisponível.');
        }

        $response = $driver->submitInfractionDefense($credentials, $infractionId, $text);

        $meta = is_array($dispute->metadata) ? $dispute->metadata : [];
        $meta['defense_response'] = $response;

        $dispute->update([
            'defense_text' => $text,
            'defended_at' => now(),
            'status' => MedDispute::STATUS_DEFENSE_SUBMITTED,
            'metadata' => $meta,
        ]);

        return $dispute->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function amountCents(array $payload, Order $order): int
    {
        $raw = $payload['value'] ?? null;
        if (is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1)) {
            $cents = (int) $raw;
            if ($cents > 0) {
                return $cents;
            }
        }
        if (is_numeric($raw)) {
            $reais = (float) $raw;
            if ($reais > 0) {
                return (int) round($reais * 100);
            }
        }

        return (int) round(((float) $order->amount) * 100);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function openedAt(array $payload): Carbon
    {
        $raw = trim((string) ($payload['infraction_created'] ?? ''));
        if ($raw === '') {
            return now();
        }

        try {
            return Carbon::parse($raw, 'UTC');
        } catch (\Throwable) {
            return now();
        }
    }
}
