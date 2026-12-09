<?php

namespace App\Services\Payout;

use App\Gateways\Bspay\BspayDriver;
use App\Gateways\Xpag\XpagDriver;
use App\Jobs\ReconcileBspayWithdrawalJob;
use App\Jobs\ReconcileVersellWithdrawalJob;
use App\Jobs\ReconcileXpagWithdrawalJob;
use App\Models\GatewayCredential;
use App\Models\Withdrawal;
use App\Services\MerchantWithdrawalService;
use App\Services\Versell\VersellWithdrawalReconcileService;
use Illuminate\Support\Facades\Log;

/**
 * Aplica efeitos financeiros de webhooks de saque somente após
 * autenticidade de origem + reconfirmação oficial (fail-closed).
 */
final class PayoutWebhookGuard
{
    /**
     * @param  array{amount?: float|int|string|null, currency?: string|null}  $claimed
     * @return array{applied: bool, result: 'paid'|'failed'|'pending'|'rejected'|null, message: string}
     */
    public static function applyConfirmedStatus(
        Withdrawal $withdrawal,
        string $provider,
        string $claimedLocalStatus,
        string $reason,
        array $claimed = []
    ): array {
        $provider = strtolower(trim($provider));
        $claimedLocalStatus = strtolower(trim($claimedLocalStatus));

        if (! in_array($withdrawal->status, ['pending', 'processing'], true)) {
            return [
                'applied' => false,
                'result' => null,
                'message' => 'Saque já finalizado localmente; evento ignorado.',
            ];
        }

        if ((string) $withdrawal->payout_provider !== $provider) {
            Log::warning('PayoutWebhookGuard: adquirente divergente', [
                'withdrawal_id' => $withdrawal->id,
                'expected' => $withdrawal->payout_provider,
                'claimed' => $provider,
            ]);

            return [
                'applied' => false,
                'result' => 'rejected',
                'message' => 'Adquirente do webhook diverge do saque.',
            ];
        }

        if (! self::amountAndCurrencyMatch($withdrawal, $claimed)) {
            Log::warning('PayoutWebhookGuard: valor/moeda divergente', [
                'withdrawal_id' => $withdrawal->id,
                'provider' => $provider,
                'claimed' => $claimed,
            ]);

            return [
                'applied' => false,
                'result' => 'rejected',
                'message' => 'Valor ou moeda divergente do saque local.',
            ];
        }

        // Versell: o reconcile service já aplica paid/failed atomicamente após GET autenticado.
        if ($provider === 'versell') {
            return self::applyVersellViaReconcile($withdrawal);
        }

        $apiStatus = self::fetchRemoteStatus($withdrawal, $provider);

        if ($apiStatus === null) {
            self::queueReconcile($withdrawal, $provider);
            Log::warning('PayoutWebhookGuard: reconfirmação indisponível (fail-closed)', [
                'withdrawal_id' => $withdrawal->id,
                'provider' => $provider,
                'claimed' => $claimedLocalStatus,
            ]);

            return [
                'applied' => false,
                'result' => 'pending',
                'message' => 'Reconfirmação indisponível; nenhuma movimentação aplicada.',
            ];
        }

        if ($apiStatus === 'paid') {
            MerchantWithdrawalService::markPaid($withdrawal->fresh());

            return [
                'applied' => true,
                'result' => 'paid',
                'message' => 'Saque confirmado via API e marcado como pago.',
            ];
        }

        if (in_array($apiStatus, ['failed', 'cancelled', 'refunded'], true)) {
            MerchantWithdrawalService::markFailed(
                $withdrawal->fresh(),
                $reason !== '' ? $reason : ('Payout '.$provider.' falhou (API='.$apiStatus.').')
            );

            return [
                'applied' => true,
                'result' => 'failed',
                'message' => 'Saque confirmado como falho via API; saldo restituído uma vez.',
            ];
        }

        // API ainda pendente — não aplica claimed do webhook.
        self::queueReconcile($withdrawal, $provider);

        return [
            'applied' => false,
            'result' => 'pending',
            'message' => 'API ainda pendente; webhook não altera saldo.',
        ];
    }

    /**
     * @return array{applied: bool, result: 'paid'|'failed'|'pending'|'rejected'|null, message: string}
     */
    private static function applyVersellViaReconcile(Withdrawal $withdrawal): array
    {
        try {
            $outcome = app(VersellWithdrawalReconcileService::class)->reconcile($withdrawal->fresh());
        } catch (\Throwable $e) {
            self::queueReconcile($withdrawal, 'versell');

            return [
                'applied' => false,
                'result' => 'pending',
                'message' => 'Reconfirmação Versell indisponível; nenhuma movimentação aplicada.',
            ];
        }

        $result = $outcome['result'] ?? null;
        if ($result === 'paid' || $result === 'failed') {
            return [
                'applied' => true,
                'result' => $result,
                'message' => (string) ($outcome['message'] ?? 'Aplicado via reconciliação Versell.'),
            ];
        }

        if ($result === null && ($outcome['api_status'] ?? null) === null) {
            self::queueReconcile($withdrawal, 'versell');
        }

        return [
            'applied' => false,
            'result' => 'pending',
            'message' => (string) ($outcome['message'] ?? 'Versell ainda pendente.'),
        ];
    }

    /**
     * @param  array{amount?: float|int|string|null, currency?: string|null}  $claimed
     */
    private static function amountAndCurrencyMatch(Withdrawal $withdrawal, array $claimed): bool
    {
        $currency = strtoupper(trim((string) ($claimed['currency'] ?? '')));
        if ($currency !== '' && $currency !== 'BRL') {
            return false;
        }

        if (! array_key_exists('amount', $claimed) || $claimed['amount'] === null || $claimed['amount'] === '') {
            return true;
        }

        $claimedAmount = round((float) $claimed['amount'], 2);
        if ($claimedAmount <= 0) {
            return true;
        }

        $localNet = round((float) $withdrawal->net_amount, 2);
        $localGross = round((float) $withdrawal->amount, 2);

        // Aceita net ou gross (±0.01) — PSPs variam o campo "amount".
        return abs($claimedAmount - $localNet) <= 0.01
            || abs($claimedAmount - $localGross) <= 0.01;
    }

    private static function fetchRemoteStatus(Withdrawal $withdrawal, string $provider): ?string
    {
        return match ($provider) {
            'bspay' => self::fetchBspay($withdrawal),
            'xpag' => self::fetchXpag($withdrawal),
            default => null,
        };
    }

    private static function fetchBspay(Withdrawal $withdrawal): ?string
    {
        $tx = trim((string) $withdrawal->payout_external_id);
        if ($tx === '') {
            return null;
        }

        $cred = GatewayCredential::resolveForPayment((int) $withdrawal->tenant_id, 'bspay')
            ?? GatewayCredential::resolveForPayment(null, 'bspay');
        if ($cred === null || ! $cred->is_connected) {
            return null;
        }
        $credentials = $cred->getDecryptedCredentials();
        if ($credentials === []) {
            return null;
        }

        try {
            return (new BspayDriver)->getCashoutStatus($tx, $credentials);
        } catch (\Throwable $e) {
            Log::warning('PayoutWebhookGuard: BSPay consulta falhou', [
                'withdrawal_id' => $withdrawal->id,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return null;
        }
    }

    private static function fetchXpag(Withdrawal $withdrawal): ?string
    {
        $tx = trim((string) $withdrawal->payout_external_id);
        if ($tx === '') {
            $tx = (string) $withdrawal->id;
        }

        $cred = GatewayCredential::resolveForPayment((int) $withdrawal->tenant_id, 'xpag')
            ?? GatewayCredential::resolveForPayment(null, 'xpag');
        if ($cred === null || ! $cred->is_connected) {
            return null;
        }
        $credentials = $cred->getDecryptedCredentials();
        if ($credentials === []) {
            return null;
        }

        try {
            return (new XpagDriver)->getTransferStatus($tx, $credentials);
        } catch (\Throwable $e) {
            Log::warning('PayoutWebhookGuard: XPag consulta falhou', [
                'withdrawal_id' => $withdrawal->id,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return null;
        }
    }

    private static function queueReconcile(Withdrawal $withdrawal, string $provider): void
    {
        $id = (int) $withdrawal->id;
        try {
            match ($provider) {
                'bspay' => ReconcileBspayWithdrawalJob::dispatch($id),
                'xpag' => ReconcileXpagWithdrawalJob::dispatch($id),
                'versell' => ReconcileVersellWithdrawalJob::dispatch($id),
                default => null,
            };
        } catch (\Throwable $e) {
            Log::warning('PayoutWebhookGuard: falha ao enfileirar reconciliação', [
                'withdrawal_id' => $id,
                'provider' => $provider,
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);
        }
    }
}
