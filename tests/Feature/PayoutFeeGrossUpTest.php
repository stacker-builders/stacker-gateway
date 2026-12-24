<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\GatewayCredential;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Payout\PayoutFeeGrossUp;
use App\Services\WithdrawalAutoPayoutService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PayoutFeeGrossUpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
            ValidateCsrfToken::class,
        ]);
    }

    public function test_woovi_defaults_to_gross_up_and_can_send_exact_net(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals table');
        }

        $this->assertTrue(PayoutFeeGrossUp::enabled('woovi'));
        Queue::fake();

        GatewayCredential::query()->whereIn('gateway_slug', ['cajupay', 'spacepag'])->delete();

        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'woovi',
        ]);
        $cred->is_connected = true;
        $cred->setEncryptedCredentials([
            'app_id' => 'app-test',
            'from_pix_key' => 'origem@pix.com',
            'woovi_admin_fee_payout_brl' => '2',
        ]);
        $cred->save();

        Http::fake([
            'https://api.woovi.com/api/v1/transfer' => Http::response([
                'transaction' => [
                    'transactionID' => 'woovi-tx-fee',
                    'status' => 'PENDING',
                ],
            ], 200),
        ]);

        $withdrawal = $this->makeWooviWithdrawal();
        $auto = app(WithdrawalAutoPayoutService::class)->attemptAutoPayout($withdrawal->fresh());
        $this->assertTrue($auto['ok'] ?? false);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/transfer')
            && ($request->data()['value'] ?? null) === 1800);

        PayoutFeeGrossUp::setEnabled('woovi', false);
        $this->assertFalse(PayoutFeeGrossUp::enabled('woovi'));

        Http::fake([
            'https://api.woovi.com/api/v1/transfer' => Http::response([
                'transaction' => [
                    'transactionID' => 'woovi-tx-net',
                    'status' => 'PENDING',
                ],
            ], 200),
        ]);

        $withdrawalExact = $this->makeWooviWithdrawal();
        $autoExact = app(WithdrawalAutoPayoutService::class)->attemptAutoPayout($withdrawalExact->fresh());
        $this->assertTrue($autoExact['ok'] ?? false);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/transfer')
            && ($request->data()['value'] ?? null) === 1600);

        $cred->delete();
        PayoutFeeGrossUp::setEnabled('woovi', true);
    }

    public function test_platform_admin_can_toggle_gateway_gross_up(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);

        $this->actingAs($admin)
            ->putJson(route('plataforma.financeiro.gateways.gross-up', ['slug' => 'woovi']), ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('enabled', false);

        $this->assertFalse(PayoutFeeGrossUp::enabled('woovi'));

        $this->actingAs($admin)
            ->putJson(route('plataforma.financeiro.gateways.gross-up', ['slug' => 'woovi']), ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('enabled', true);

        $this->assertTrue(PayoutFeeGrossUp::enabled('woovi'));
    }

    private function makeWooviWithdrawal(): Withdrawal
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill([
            'tenant_id' => $seller->id,
            'payout_settings' => [
                'woovi_pix_key' => 'destino@pix.com',
                'woovi_pix_key_type' => 'email',
                'payout_pix_key' => 'destino@pix.com',
                'payout_pix_key_type' => 'email',
            ],
        ])->save();

        return Withdrawal::query()->create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'amount' => 20,
            'fee_amount' => 4,
            'net_amount' => 16,
            'bucket' => 'pix',
            'status' => 'pending',
            'currency' => 'BRL',
        ]);
    }
}
