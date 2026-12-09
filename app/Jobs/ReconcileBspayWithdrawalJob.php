<?php

namespace App\Jobs;

use App\Gateways\Bspay\BspayDriver;
use App\Models\GatewayCredential;
use App\Models\Withdrawal;
use App\Services\MerchantWithdrawalService;
use App\Support\Rls\AppliesRlsJobCleanup;
use App\Support\Rls\RunsUnderRls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ReconcileBspayWithdrawalJob implements ShouldQueue
{
    use AppliesRlsJobCleanup;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use RunsUnderRls;
    use SerializesModels;

    public int $timeout = 90;

    public function __construct(public int $withdrawalId) {}

    public function handle(): void
    {
        $this->runUnderWithdrawalRls($this->withdrawalId, function () {
        $withdrawal = Withdrawal::query()->find($this->withdrawalId);
        if ($withdrawal === null
            || ! in_array($withdrawal->status, ['pending', 'processing'], true)
            || $withdrawal->payout_provider !== 'bspay') {
            return;
        }

        $tx = trim((string) $withdrawal->payout_external_id);
        if ($tx === '') {
            return;
        }

        $cred = GatewayCredential::resolveForPayment(null, 'bspay');
        if ($cred === null || ! $cred->is_connected) {
            $this->maybeReleaseForRetry();

            return;
        }

        $credentials = $cred->getDecryptedCredentials();
        if ($credentials === []) {
            return;
        }

        $driver = new BspayDriver;
        try {
            $apiStatus = $driver->getCashoutStatus($tx, $credentials);
        } catch (\Throwable $e) {
            Log::warning('ReconcileBspayWithdrawalJob: falha na consulta', [
                'withdrawal_id' => $this->withdrawalId,
                'message' => $e->getMessage(),
            ]);
            $this->maybeReleaseForRetry();

            return;
        }

        if ($apiStatus === 'paid') {
            MerchantWithdrawalService::markPaid($withdrawal->fresh());

            return;
        }

        if (in_array($apiStatus, ['cancelled', 'failed'], true)) {
            MerchantWithdrawalService::markFailed(
                $withdrawal->fresh(),
                'Payout BSPay falhou (reconciliação): '.(string) $apiStatus
            );

            return;
        }

        $this->maybeReleaseForRetry();
        });
    }

    private function maybeReleaseForRetry(): void
    {
        if (config('queue.default') === 'sync') {
            return;
        }

        if ($this->attempts() >= 36) {
            // Fail-closed: sem confirmação oficial da API, não restituir saldo.
            Log::warning('ReconcileBspayWithdrawalJob: esgotou tentativas sem status terminal da API', [
                'withdrawal_id' => $this->withdrawalId,
            ]);

            return;
        }

        $this->release(120);
    }
}
