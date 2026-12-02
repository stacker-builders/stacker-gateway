<?php

namespace App\Services\Woovi;

use App\Models\MedDispute;
use App\Models\Order;
use App\Services\Med\MedEmailNotifications;
use App\Services\Med\MedPolicyService;
use App\Services\Med\MedResolutionService;
use App\Services\PlatformOrderAdminService;
use Illuminate\Support\Facades\Log;

/**
 * MED Pix Woovi (OPENPIX:DISPUTE_*) → MedDispute + pedido/carteira.
 *
 * A evidência segue no painel da Woovi; aqui sincronizamos abertura e resultado.
 * DISPUTE_ACCEPTED devolve o valor ao pagador (perdida). DISPUTE_REJECTED mantém o valor (ganha).
 */
class WooviMedService
{
    public const REMOTE_ID_PREFIX = 'woovi:';

    public function __construct(
        protected MedPolicyService $policy,
        protected MedResolutionService $resolution,
        protected MedEmailNotifications $notifications,
    ) {}

    public static function isWooviDispute(MedDispute $dispute): bool
    {
        $meta = is_array($dispute->metadata) ? $dispute->metadata : [];
        if (($meta['provider'] ?? null) === 'woovi') {
            return true;
        }

        $id = trim((string) ($dispute->cajupay_dispute_id ?? ''));

        return str_starts_with($id, self::REMOTE_ID_PREFIX);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhookEvent(string $event, array $payload, Order $order): ?MedDispute
    {
        $dispute = $this->disputeNode($payload);
        $endToEndId = $this->endToEndId($dispute);
        if ($endToEndId === '') {
            Log::info('WooviMed: webhook sem endToEndId', [
                'event' => $event,
                'order_id' => $order->id,
            ]);

            return null;
        }

        return match ($event) {
            'OPENPIX:DISPUTE_CREATED' => $this->syncOpened($order, $dispute, $payload),
            'OPENPIX:DISPUTE_ACCEPTED' => $this->syncResolved($order, $dispute, $payload, 'lost'),
            'OPENPIX:DISPUTE_REJECTED' => $this->syncResolved($order, $dispute, $payload, 'won'),
            'OPENPIX:DISPUTE_CANCELED' => $this->syncResolved($order, $dispute, $payload, 'cancelled'),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $dispute
     * @param  array<string, mixed>  $raw
     */
    public function syncOpened(Order $order, array $dispute, array $raw = []): MedDispute
    {
        $endToEndId = $this->endToEndId($dispute);
        if ($endToEndId === '') {
            throw new \InvalidArgumentException('endToEndId ausente no webhook Woovi.');
        }

        $remoteKey = self::REMOTE_ID_PREFIX.$endToEndId;
        $existing = MedDispute::query()->where('cajupay_dispute_id', $remoteKey)->first();
        if ($existing !== null && ! $existing->isOpen()) {
            $meta = is_array($existing->metadata) ? $existing->metadata : [];
            $meta['last_sync'] = $dispute;
            $existing->update(['metadata' => $meta]);

            return $existing->fresh();
        }

        $responsibleParty = $this->policy->responsiblePartyForOrder($order);
        $status = MedDispute::STATUS_OPEN;
        if ($existing !== null && $existing->status === MedDispute::STATUS_DEFENSE_SUBMITTED) {
            $status = MedDispute::STATUS_DEFENSE_SUBMITTED;
        }

        $created = $existing === null;
        $reason = trim((string) ($dispute['disputeReason'] ?? $dispute['reason'] ?? ''));

        $record = MedDispute::query()->updateOrCreate(
            ['cajupay_dispute_id' => $remoteKey],
            [
                'order_id' => $order->id,
                'tenant_id' => (int) $order->tenant_id,
                'responsible_party' => $responsibleParty,
                'cajupay_payment_id' => trim((string) ($order->gateway_id ?? '')),
                'status' => $status,
                'outcome' => null,
                'amount_cents' => $this->amountCents($dispute, $order),
                'currency' => 'BRL',
                'txid' => $endToEndId,
                'reason' => $reason !== '' ? $reason : null,
                'reason_code' => 'MED',
                'opened_at' => $existing?->opened_at ?? now(),
                'metadata' => [
                    'provider' => 'woovi',
                    'woovi_end_to_end_id' => $endToEndId,
                    'woovi_status' => (string) ($dispute['status'] ?? 'OPEN'),
                    'webhook' => $raw !== [] ? $raw : $dispute,
                ],
            ]
        );

        if ($this->policy->shouldHoldTenantBalance($record) && ! in_array($order->fresh()->status, ['disputed'], true)) {
            try {
                PlatformOrderAdminService::markDisputed($order->fresh());
            } catch (\InvalidArgumentException) {
                //
            }
        }

        if ($created) {
            $this->notifications->medOpened($record->fresh());
        }

        return $record->fresh();
    }

    /**
     * @param  array<string, mixed>  $dispute
     * @param  array<string, mixed>  $raw
     */
    public function syncResolved(Order $order, array $dispute, array $raw, string $outcome): MedDispute
    {
        $outcome = match (strtolower($outcome)) {
            'lost' => 'lost',
            'cancelled', 'canceled' => 'cancelled',
            default => 'won',
        };

        $record = $this->findOrOpen($order, $dispute, $raw);
        if (! $record->isOpen()) {
            $meta = is_array($record->metadata) ? $record->metadata : [];
            $meta['webhook_resolved'] = $raw !== [] ? $raw : $dispute;
            $record->update(['metadata' => $meta]);

            return $record->fresh();
        }

        $mappedStatus = match ($outcome) {
            'lost' => MedDispute::STATUS_RESOLVED_LOST,
            'cancelled' => MedDispute::STATUS_CANCELLED,
            default => MedDispute::STATUS_RESOLVED_WON,
        };

        $meta = is_array($record->metadata) ? $record->metadata : [];
        $meta['woovi_status'] = (string) ($dispute['status'] ?? $outcome);
        $meta['webhook_resolved'] = $raw !== [] ? $raw : $dispute;

        $record->update([
            'status' => $mappedStatus,
            'outcome' => $outcome,
            'resolved_at' => now(),
            'metadata' => $meta,
        ]);

        $this->resolution->applyWalletOutcome($record->fresh(), $outcome);
        $this->notifications->medResolved($record->fresh());

        return $record->fresh();
    }

    /**
     * Registra a defesa localmente. As evidências são enviadas no painel da Woovi.
     */
    public function submitDefense(MedDispute $dispute, string $text): MedDispute
    {
        if (! $dispute->isOpen()) {
            throw new \InvalidArgumentException('Esta disputa não está aberta para defesa.');
        }

        $text = trim($text);
        if ($text === '') {
            throw new \InvalidArgumentException('Informe o texto da defesa.');
        }
        if (mb_strlen($text) > 10000) {
            throw new \InvalidArgumentException('A defesa pode ter no máximo 10000 caracteres.');
        }

        $meta = is_array($dispute->metadata) ? $dispute->metadata : [];
        $meta['woovi_status'] = 'defense_local';
        $meta['defense_panel_required'] = true;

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
     * @return array<string, mixed>
     */
    private function disputeNode(array $payload): array
    {
        $dispute = $payload['dispute'] ?? null;

        return is_array($dispute) ? $dispute : [];
    }

    /**
     * @param  array<string, mixed>  $dispute
     */
    private function endToEndId(array $dispute): string
    {
        foreach (['endToEndId', 'end_to_end_id', 'txid'] as $key) {
            $value = $dispute[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $dispute
     * @param  array<string, mixed>  $raw
     */
    private function findOrOpen(Order $order, array $dispute, array $raw): MedDispute
    {
        $endToEndId = $this->endToEndId($dispute);
        if ($endToEndId !== '') {
            $existing = MedDispute::query()
                ->where('cajupay_dispute_id', self::REMOTE_ID_PREFIX.$endToEndId)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $open = MedDispute::query()
            ->where('order_id', $order->id)
            ->open()
            ->latest('id')
            ->first();
        if ($open !== null && self::isWooviDispute($open)) {
            return $open;
        }

        return $this->syncOpened($order, $dispute, $raw);
    }

    /**
     * @param  array<string, mixed>  $dispute
     */
    private function amountCents(array $dispute, Order $order): int
    {
        $value = $dispute['value'] ?? null;
        if (is_numeric($value)) {
            return (int) $value;
        }

        return (int) round(((float) $order->amount) * 100);
    }
}
