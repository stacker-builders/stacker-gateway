<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Jobs\ReconcilePushinPayWithdrawalJob;
use App\Models\GatewayCredential;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Payout\PayoutDestinationValidator;
use App\Services\WithdrawalAutoPayoutService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PushinPayPayoutAndWebhookTest extends TestCase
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

    protected function tearDown(): void
    {
        Setting::set('platform_payout_gateway', null, null);
        GatewayCredential::query()->where('gateway_slug', 'pushinpay')->delete();
        parent::tearDown();
    }

    public function test_auto_pushinpay_persists_pending_and_dispatches_reconcile_job(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals table');
        }

        $this->seedPushinPayCredential();
        Queue::fake();

        Http::fake([
            'api.pushinpay.com.br/api/pix/cashOut' => Http::response([
                'id' => 'pp-cashout-99',
                'status' => 'created',
                'value' => 10000,
            ], 200),
        ]);

        $w = $this->makeWithdrawal(100, 0, 100, [
            'payout_pix_key' => '11119854997',
            'payout_pix_key_type' => 'cpf',
        ]);

        $auto = app(WithdrawalAutoPayoutService::class)->attemptAutoPayout($w->fresh());

        $this->assertTrue($auto['ok'] ?? false);
        $this->assertTrue($auto['pending'] ?? false);

        $fresh = $w->fresh();
        $this->assertSame('pushinpay', $fresh->payout_provider);
        $this->assertSame('pp-cashout-99', $fresh->payout_external_id);
        Queue::assertPushed(ReconcilePushinPayWithdrawalJob::class);
    }

    public function test_webhook_paid_persists_pix_payer_name_and_cpf(): void
    {
        $this->seedPushinPayCredential();

        $user = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createTestProduct(['tenant_id' => 1]);
        $transactionId = 'A3869235-B1B4-4140-A1B5-06C53066C6B8';

        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 19.90,
            'email' => 'buyer@test.com',
            'cpf' => '11144477735',
            'gateway' => 'pushinpay',
            'gateway_id' => $transactionId,
            'payment_method' => 'pix',
        ]);

        Http::fake([
            'api.pushinpay.com.br/api/transactions/'.$transactionId => Http::response([
                'id' => $transactionId,
                'status' => 'paid',
                'value' => 1990,
            ], 200),
        ]);

        $this->postSignedGatewayWebhook('/webhooks/gateways/pushinpay', [
            'id' => $transactionId,
            'value' => '1990',
            'status' => 'paid',
            'end_to_end_id' => 'E18236120202612222356s02a7eb36e9',
            'payer_name' => 'Luana Jaqueline Nanzer',
            'payer_national_registration' => '37342724831',
        ], 'test-webhook-secret')
            ->assertOk()
            ->assertJson(['received' => true]);

        $fresh = $order->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame('11144477735', $fresh->cpf);
        $this->assertSame('Luana Jaqueline Nanzer', $fresh->metadata['pix_payer_name'] ?? null);
        $this->assertSame('37342724831', $fresh->metadata['pix_payer_document'] ?? null);
    }

    public function test_webhook_paid_fills_pixgo_placeholder_from_pushinpay_payer(): void
    {
        $this->seedPushinPayCredential();
        $transactionId = 'A3869235-B1B4-4140-A1B5-06C53066C6B9';

        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => null,
            'product_id' => null,
            'status' => 'pending',
            'amount' => 10,
            'email' => 'pixgo+2f36aef7-83fe-4a83-a8de-3c455812dfaf@pixgo.local',
            'cpf' => null,
            'gateway' => 'pushinpay',
            'gateway_id' => $transactionId,
            'payment_method' => 'pix',
            'metadata' => [
                'source' => 'pixgo',
                'consumer_name' => 'Comprador',
                'pixgo_placeholder_name' => true,
                'pixgo_placeholder_email' => true,
                'pixgo_placeholder_cpf' => true,
            ],
        ]);

        Http::fake([
            'api.pushinpay.com.br/api/transactions/'.$transactionId => Http::response([
                'id' => $transactionId,
                'status' => 'paid',
                'value' => 1000,
            ], 200),
        ]);

        $this->postSignedGatewayWebhook('/webhooks/gateways/pushinpay', [
            'id' => $transactionId,
            'value' => '1000',
            'status' => 'paid',
            'end_to_end_id' => 'E18236120202612222356s02a7eb36e9',
            'payer_name' => 'Luana Jaqueline Nanzer',
            'payer_national_registration' => '37342724831',
        ], 'test-webhook-secret')
            ->assertOk()
            ->assertJson(['received' => true]);

        $fresh = $order->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame('37342724831', $fresh->cpf);
        $this->assertSame('Luana Jaqueline Nanzer', $fresh->metadata['consumer_name'] ?? null);
        $this->assertSame('Luana Jaqueline Nanzer', $fresh->metadata['pix_payer_name'] ?? null);
        $this->assertSame('37342724831', $fresh->metadata['pix_payer_document'] ?? null);
    }

    public function test_webhook_cashout_paid_marks_withdrawal_paid(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals table');
        }

        $this->seedPushinPayCredential();
        $w = $this->makeWithdrawal(50, 0, 50, [
            'payout_pix_key' => '11119854997',
            'payout_pix_key_type' => 'cpf',
        ]);
        $w->update([
            'status' => 'processing',
            'payout_provider' => 'pushinpay',
            'payout_external_id' => 'pp-cashout-paid',
        ]);

        Http::fake([
            'api.pushinpay.com.br/api/transactions/pp-cashout-paid' => Http::response([
                'id' => 'pp-cashout-paid',
                'status' => 'paid',
                'value' => 5000,
            ], 200),
        ]);

        $this->postSignedGatewayWebhook('/webhooks/gateways/pushinpay', [
            'id' => 'pp-cashout-paid',
            'value' => 5000,
            'status' => 'paid',
            'end_to_end_id' => 'E-PP-1',
        ], 'test-webhook-secret')
            ->assertOk()
            ->assertJson(['received' => true]);

        $this->assertSame('paid', $w->fresh()->status);
    }

    public function test_webhook_cashout_canceled_marks_withdrawal_failed(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals table');
        }

        $this->seedPushinPayCredential();
        $w = $this->makeWithdrawal(50, 0, 50, [
            'payout_pix_key' => '11119854997',
            'payout_pix_key_type' => 'cpf',
        ]);
        $w->update([
            'status' => 'processing',
            'payout_provider' => 'pushinpay',
            'payout_external_id' => 'pp-cashout-cancel',
        ]);

        Http::fake([
            'api.pushinpay.com.br/api/transactions/pp-cashout-cancel' => Http::response([
                'id' => 'pp-cashout-cancel',
                'status' => 'canceled',
                'value' => 5000,
            ], 200),
        ]);

        $this->postSignedGatewayWebhook('/webhooks/gateways/pushinpay', [
            'id' => 'pp-cashout-cancel',
            'value' => 5000,
            'status' => 'canceled',
        ], 'test-webhook-secret')
            ->assertOk()
            ->assertJson(['received' => true]);

        $this->assertSame('failed', $w->fresh()->status);
    }

    public function test_seller_needs_cpf_or_cnpj_for_pushinpay_payout_destination(): void
    {
        $this->seedPushinPayCredential();
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill([
            'payout_settings' => [
                'payout_pix_key' => 'destino@pix.com',
                'payout_pix_key_type' => 'email',
            ],
        ])->save();

        $ready = PayoutDestinationValidator::assertReadyForWithdrawal($seller, 'pushinpay');
        $this->assertFalse($ready['ok'] ?? true);

        $seller->forceFill([
            'payout_settings' => [
                'payout_pix_key' => '11119854997',
                'payout_pix_key_type' => 'cpf',
            ],
        ])->save();

        $ready = PayoutDestinationValidator::assertReadyForWithdrawal($seller->fresh(), 'pushinpay');
        $this->assertTrue($ready['ok'] ?? false);
    }

    public function test_withdrawals_index_lists_connected_pushinpay(): void
    {
        $this->seedPushinPayCredential();

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('plataforma.saques.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Platform/Withdrawals/Index')
                ->has('cashout_acquirers')
                ->where('cashout_acquirers', fn ($list) => collect($list)->contains(
                    fn ($acquirer) => ($acquirer['slug'] ?? null) === 'pushinpay'
                ))
            );
    }

    public function test_admin_approve_sends_payout_to_selected_pushinpay(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals table');
        }

        $this->seedPushinPayCredential();
        Setting::set('platform_payout_gateway', 'cajupay', null);
        \App\Services\Withdrawal\WithdrawalPolicyService::setManualApprovalPin('9999');

        Queue::fake();
        Http::fake([
            'api.pushinpay.com.br/api/pix/cashOut' => Http::response([
                'id' => 'pp-cashout-chosen',
                'status' => 'created',
                'value' => 8000,
            ], 200),
        ]);

        $w = $this->makeWithdrawal(80, 0, 80, [
            'payout_pix_key' => '11119854997',
            'payout_pix_key_type' => 'cpf',
        ]);

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);

        $response = $this->actingAs($admin)->post(route('plataforma.financeiro.saques.approve', $w), [
            'payout_manual' => false,
            'manual_approval_pin' => '9999',
            'payout_acquirer' => 'pushinpay',
        ]);

        $response->assertRedirect(route('plataforma.saques.index'));
        $response->assertSessionHas('success');

        $fresh = $w->fresh();
        $this->assertSame('pushinpay', $fresh->payout_provider);
        $this->assertSame('pp-cashout-chosen', $fresh->payout_external_id);
        Queue::assertPushed(ReconcilePushinPayWithdrawalJob::class);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function seedPushinPayCredential(array $extra = []): void
    {
        Setting::set('platform_payout_gateway', 'pushinpay', null);
        GatewayCredential::query()->whereIn('gateway_slug', [
            'cajupay', 'spacepag', 'woovi', 'bspay', 'versell', 'xflow', 'okto', 'xpag', 'onlyup',
        ])->delete();

        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'pushinpay',
        ]);
        $cred->is_connected = true;
        $cred->setEncryptedCredentials(array_merge([
            'api_token' => 'tok',
            'webhook_secret' => 'test-webhook-secret',
            'sandbox' => false,
        ], $extra));
        $cred->save();
    }

    /**
     * @param  array<string, mixed>  $payoutSettings
     */
    private function makeWithdrawal(float $amount, float $fee, float $net, array $payoutSettings): Withdrawal
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill([
            'tenant_id' => $seller->id,
            'payout_settings' => $payoutSettings,
        ])->save();

        return Withdrawal::query()->create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'amount' => $amount,
            'fee_amount' => $fee,
            'net_amount' => $net,
            'bucket' => 'pix',
            'status' => 'pending',
            'currency' => 'BRL',
        ]);
    }
}
