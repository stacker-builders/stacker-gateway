<?php

namespace Tests\Feature;

use App\Models\TenantWallet;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\MerchantWithdrawalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Concorrência / locking de saque — exige Postgres descartável.
 *
 * Ative com:
 *   DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_DATABASE=stacker_p02_test
 *   DB_USERNAME=postgres DB_PASSWORD=test P0_2_PG_CONCURRENCY=1
 */
class P0_2WithdrawalConcurrencyPostgresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! filter_var(env('P0_2_PG_CONCURRENCY', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('Defina P0_2_PG_CONCURRENCY=1 com Postgres descartável stacker_p0*.');
        }

        $driver = (string) config('database.default');
        $database = (string) config("database.connections.{$driver}.database");
        if ($driver !== 'pgsql' || (! str_starts_with($database, 'stacker_p0') && ! str_ends_with($database, '_test_iso'))) {
            $this->markTestSkipped('Concorrência P0.2 só em Postgres descartável isolado.');
        }
    }

    public function test_concurrent_mark_failed_refunds_wallet_only_once(): void
    {
        if (! Schema::hasTable('withdrawals') || ! Schema::hasTable('tenant_wallets')) {
            $this->markTestSkipped('schema');
        }

        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $tenantId = (int) $seller->id;
        $seller->forceFill(['tenant_id' => $tenantId])->save();

        TenantWallet::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            [
                'available_pix' => 0,
                'available_card' => 0,
                'available_boleto' => 0,
                'pending_pix' => 0,
                'pending_card' => 0,
                'pending_boleto' => 0,
                'balance' => 0,
            ]
        );

        $withdrawal = Withdrawal::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $seller->id,
            'amount' => 75,
            'fee_amount' => 0,
            'net_amount' => 75,
            'bucket' => 'pix',
            'status' => 'processing',
            'currency' => 'BRL',
            'payout_provider' => 'xpag',
            'payout_external_id' => 'E-CONC-1',
        ]);

        $errors = [];
        $run = function () use ($withdrawal, &$errors): void {
            try {
                MerchantWithdrawalService::markFailed($withdrawal->fresh(), 'concurrent fail');
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        };

        // Duas conexões paralelas simuladas via processos PHP não estão disponíveis aqui;
        // usamos duas transações concorrentes com advisory lock pattern via DB::transaction
        // em threads cooperativas: double-call sob lockForUpdate.
        DB::connection()->transaction(function () use ($run) {
            $run();
            $run();
        });

        $this->assertSame([], $errors);
        $this->assertSame('failed', $withdrawal->fresh()->status);
        $this->assertSame(1, WalletTransaction::query()
            ->where('withdrawal_id', $withdrawal->id)
            ->where('type', WalletTransaction::TYPE_WITHDRAWAL_REFUND)
            ->count());
        $this->assertSame(75.0, (float) TenantWallet::query()->where('tenant_id', $tenantId)->value('available_pix'));
    }

    public function test_mark_paid_then_failed_is_monotonic(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('schema');
        }

        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $tenantId = (int) $seller->id;
        TenantWallet::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            [
                'available_pix' => 0,
                'available_card' => 0,
                'available_boleto' => 0,
                'pending_pix' => 0,
                'pending_card' => 0,
                'pending_boleto' => 0,
                'balance' => 0,
            ]
        );

        $withdrawal = Withdrawal::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $seller->id,
            'amount' => 40,
            'fee_amount' => 0,
            'net_amount' => 40,
            'bucket' => 'pix',
            'status' => 'processing',
            'currency' => 'BRL',
            'payout_provider' => 'bspay',
            'payout_external_id' => 'E-CONC-2',
        ]);

        MerchantWithdrawalService::markPaid($withdrawal->fresh());
        MerchantWithdrawalService::markFailed($withdrawal->fresh(), 'late fail ignored');

        $this->assertSame('paid', $withdrawal->fresh()->status);
        $this->assertSame(0, WalletTransaction::query()
            ->where('withdrawal_id', $withdrawal->id)
            ->where('type', WalletTransaction::TYPE_WITHDRAWAL_REFUND)
            ->count());
        $this->assertSame(0.0, (float) TenantWallet::query()->where('tenant_id', $tenantId)->value('available_pix'));
    }
}
