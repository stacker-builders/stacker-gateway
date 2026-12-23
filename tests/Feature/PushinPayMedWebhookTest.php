<?php

namespace Tests\Feature;

use App\Models\MedDispute;
use App\Models\Order;
use App\Models\Setting;
use App\Models\TenantWallet;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\OrderCompletedWalletCreditor;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PushinPayMedWebhookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'queue.default' => 'sync',
            'getfy.api.inbound_webhooks_async' => false,
        ]);
    }

    public function test_med_created_opens_dispute_and_holds_seller_balance(): void
    {
        if (! Schema::hasTable('med_disputes') || ! Schema::hasTable('wallet_transactions') || ! Schema::hasTable('tenant_wallets')) {
            $this->markTestSkipped('med or wallet tables');
        }

        Setting::set('merchant_settlement_rules', [
            'pix' => ['days_to_available' => 0, 'reserve_percent' => 0],
            'card' => ['days_to_available' => 0, 'reserve_percent' => 0],
            'boleto' => ['days_to_available' => 0, 'reserve_percent' => 0],
        ], null);

        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $buyer = User::factory()->create(['role' => User::ROLE_ALUNO]);
        $product = $this->createTestProduct(['tenant_id' => (int) $seller->id]);
        $transactionId = 'A377D663-D8B7-45CE-91E3-0B5946341F5B';

        $order = Order::create([
            'tenant_id' => (int) $seller->id,
            'user_id' => $buyer->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 19.98,
            'email' => 'buyer@test.com',
            'payment_method' => 'pix',
            'gateway' => 'pushinpay',
            'gateway_id' => $transactionId,
        ]);

        OrderCompletedWalletCreditor::credit($order->fresh());
        $before = TenantWallet::query()->where('tenant_id', $seller->id)->first();
        $this->assertNotNull($before);
        $availableBefore = (float) $before->available_pix;

        $this->seedInboundWebhookSecret('pushinpay');
        $this->postSignedGatewayWebhook('/webhooks/gateways/pushinpay', $this->medCreatedPayload($transactionId), 'test-webhook-secret')
            ->assertOk()
            ->assertJson(['received' => true]);

        $this->assertSame('disputed', $order->fresh()->status);
        $this->assertDatabaseHas('med_disputes', [
            'order_id' => $order->id,
            'cajupay_dispute_id' => 'pushinpay:210246',
            'status' => MedDispute::STATUS_OPEN,
            'reason_code' => 'MED',
            'amount_cents' => 1998,
            'txid' => 'E10573521202612151609Y01vdjmDXyE',
        ]);

        $after = TenantWallet::query()->where('tenant_id', $seller->id)->first();
        $this->assertLessThan($availableBefore, (float) $after->available_pix);
        $this->assertGreaterThan(0, (float) $after->pending_pix);
        $this->assertDatabaseHas('wallet_transactions', [
            'order_id' => $order->id,
            'tenant_id' => $seller->id,
            'type' => WalletTransaction::TYPE_MED_HOLD,
        ]);
    }

    public function test_med_created_is_idempotent(): void
    {
        if (! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('med_disputes table');
        }

        $order = $this->paidOrder('tx-pushin-med-2');
        $this->seedInboundWebhookSecret('pushinpay');
        $payload = $this->medCreatedPayload('tx-pushin-med-2', '210247');

        $this->postSignedGatewayWebhook('/webhooks/gateways/pushinpay', $payload, 'test-webhook-secret')->assertOk();
        $this->postSignedGatewayWebhook('/webhooks/gateways/pushinpay', $payload, 'test-webhook-secret')->assertOk();

        $this->assertSame(1, MedDispute::query()->where('order_id', $order->id)->count());
        $this->assertSame('disputed', $order->fresh()->status);
    }

    public function test_med_created_accepts_default_pushinpay_token_header(): void
    {
        if (! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('med_disputes table');
        }

        $order = $this->paidOrder('tx-pushin-med-token');
        $this->seedInboundWebhookSecret('pushinpay');
        $payload = $this->medCreatedPayload('tx-pushin-med-token', '210250');
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->call(
            'POST',
            '/webhooks/gateways/pushinpay',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_PUSHINPAY_TOKEN' => 'test-webhook-secret',
            ],
            $raw
        )->assertOk()->assertJson(['received' => true]);

        $this->assertSame('disputed', $order->fresh()->status);
    }

    public function test_med_created_accepts_panel_authorization_header(): void
    {
        if (! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('med_disputes table');
        }

        $order = $this->paidOrder('tx-pushin-med-auth');
        $this->seedInboundWebhookSecret('pushinpay');
        $payload = $this->medCreatedPayload('tx-pushin-med-auth', '210251');

        $this->call(
            'POST',
            '/webhooks/gateways/pushinpay',
            $payload,
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'HTTP_AUTHORIZATION' => 'test-webhook-secret',
            ]
        )->assertOk()->assertJson(['received' => true]);

        $this->assertSame('disputed', $order->fresh()->status);
    }

    public function test_med_created_without_signature_is_rejected(): void
    {
        if (! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('med_disputes table');
        }

        $this->paidOrder('tx-pushin-med-3');
        $this->seedInboundWebhookSecret('pushinpay');

        $this->call(
            'POST',
            '/webhooks/gateways/pushinpay',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($this->medCreatedPayload('tx-pushin-med-3', '210248'), JSON_THROW_ON_ERROR)
        )->assertUnauthorized();

        $this->assertSame(0, MedDispute::query()->count());
    }

    public function test_med_created_without_order_returns_not_found(): void
    {
        $this->seedInboundWebhookSecret('pushinpay');

        $this->postSignedGatewayWebhook(
            '/webhooks/gateways/pushinpay',
            $this->medCreatedPayload('tx-inexistente', '210249'),
            'test-webhook-secret'
        )->assertNotFound();
    }

    private function paidOrder(string $transactionId): Order
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $product = $this->createTestProduct(['tenant_id' => (int) $seller->id]);

        return Order::create([
            'tenant_id' => (int) $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 19.98,
            'email' => 'buyer@test.com',
            'payment_method' => 'pix',
            'gateway' => 'pushinpay',
            'gateway_id' => $transactionId,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function medCreatedPayload(string $transactionId, string $infractionId = '210246'): array
    {
        return [
            'event' => 'med_created',
            'infraction_id' => $infractionId,
            'transaction_id' => $transactionId,
            'end_to_end_id' => 'E10573521202612151609Y01vdjmDXyE',
            'value' => '1998',
            'status_transaction' => 'paid',
            'description' => 'Usuário pagador contestou a transação via fluxo formal previsto pelo MED.',
            'infraction_created' => '2026-12-15 16:19:01',
            'automatic_defense_enabled' => '0',
            'automatic_defense_sent' => '0',
        ];
    }
}
