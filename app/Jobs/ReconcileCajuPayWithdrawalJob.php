<?php

namespace App\Jobs;

use App\Models\Withdrawal;
use App\Services\CajuPay\CajuPayWithdrawalReconcileService;
use App\Services\MerchantWithdrawalService;
use App\Support\Rls\AppliesRlsJobCleanup;
use App\Support\Rls\RunsUnderRls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Consulta status do payout na CajuPay até o saque constar como pago (fallback ao webhook).
 * Intervalo: 2 min entre tentativas; máximo 30 tentativas (~1 h).
 * Se a API permanecer desconhecida/null após o máximo, NÃO estorna — deixa pending para o admin.
 */
class ReconcileCajuPayWithdrawalJob implements ShouldQueue
{
    use AppliesRlsJobCleanup;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use RunsUnderRls;
    use SerializesModels;

    public const MAX_ATTEMPTS = 30;

    public const RELEASE_SECONDS = 120;

    public int $timeout = 90;

    public function __construct(public int $withdrawalId) {}

    public function handle(?CajuPayWithdrawalReconcileService $reconcile = null): void
    {
        $reconcile ??= app(CajuPayWithdrawalReconcileService::class);

        $this->runUnderWithdrawalRls($this->withdrawalId, function () use ($reconcile) {
            $withdrawal = Withdrawal::query()->find($this->withdrawalId);
            if ($withdrawal === null
                || ! in_array($withdrawal->status, ['pending', 'processing'], true)
                || $withdrawal->payout_provider !== 'cajupay') {
                return;
            }

            $externalId = trim((string) $withdrawal->payout_external_id);
            if ($externalId === '') {
                return;
            }

            $outcome = $reconcile->reconcile($withdrawal);
            $this->recordAttemptMeta($withdrawal->fresh() ?? $withdrawal, $outcome['api_status'] ?? null);

            if (($outcome['result'] ?? null) === 'paid' || ($outcome['result'] ?? null) === 'failed') {
                return;
            }

            $this->maybeReleaseForRetry($outcome['api_status'] ?? null);
        });
    }

    private function recordAttemptMeta(Withdrawal $withdrawal, ?string $apiStatus): void
    {
        $meta = is_array($withdrawal->payout_meta) ? $withdrawal->payout_meta : [];
        $meta['reconcile_attempt'] = $this->attempts();
        $meta['reconcile_last_at'] = now()->toIso8601String();
        $meta['reconcile_last_api_status'] = $apiStatus;
        $withdrawal->update(['payout_meta' => $meta]);
    }

    private function maybeReleaseForRetry(?string $apiStatus): void
    {
        if (config('queue.default') === 'sync') {
            return;
        }

        if ($this->attempts() >= self::MAX_ATTEMPTS) {
            $withdrawal = Withdrawal::query()->find($this->withdrawalId);
            if ($withdrawal === null || ! in_array($withdrawal->status, ['pending', 'processing'], true)) {
                return;
            }

            // Só estorna se a Caju confirmou falha. Status null/desconhecido pode ser PIX já pago.
            if ($apiStatus === 'failed') {
                MerchantWithdrawalService::markFailed(
                    $withdrawal->fresh(),
                    'Payout CajuPay falhou na API (reconciliação).'
                );

                return;
            }

            $meta = is_array($withdrawal->payout_meta) ? $withdrawal->payout_meta : [];
            $meta['reconcile_exhausted'] = true;
            $meta['reconcile_exhausted_at'] = now()->toIso8601String();
            $meta['reconcile_exhausted_api_status'] = $apiStatus;
            $withdrawal->update(['payout_meta' => $meta]);

            Log::warning('ReconcileCajuPayWithdrawalJob: tentativas esgotadas sem confirmação definitiva', [
                'withdrawal_id' => $this->withdrawalId,
                'api_status' => $apiStatus,
            ]);

            return;
        }

        $this->release(self::RELEASE_SECONDS);
    }
}
