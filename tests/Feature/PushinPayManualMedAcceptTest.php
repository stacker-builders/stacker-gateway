<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\InboundGatewayWebhook;
use App\Models\MedDispute;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PushinPayManualMedAcceptTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'queue.default' => 'sync',
            'getfy.api.inbound_webhooks_async' => false,
        ]);
        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
            ValidateCsrfToken::class,
        ]);
    }

    public function test_admin_sees_accept_button_flag_on_401_med_webhook(): void
    {
        if (! Schema::hasTable('inbound_gateway_webhooks') || ! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('inbound or med tables');
        }

        $this->paidOrder('tx-manual-med-list');
        $this->seedInboundWebhookSecret('pushinpay', 'test-webhook-secret', null, ['api_token' => 'tok-manual']);

        $this->call(
            'POST',
            '/webhooks/gateways/pushinpay',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($this->medCreatedPayload('tx-manual-med-list', '218273'), JSON_THROW_ON_ERROR)
        )->assertUnauthorized();

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);

        $this->actingAs($admin)
            ->get('/plataforma/webhooks?gateway=pushinpay')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Platform/Webhooks/Index')
                ->where('webhooks.data.0.event', 'med_created')
                ->where('webhooks.data.0.http_status', 401)
                ->where('webhooks.data.0.can_accept_med', true)
                ->where('webhooks.data.0.med_validated', false)
            );
    }

    public function test_admin_can_accept_401_med_after_pushinpay_confirms_infraction(): void
    {
        if (! Schema::hasTable('inbound_gateway_webhooks') || ! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('inbound or med tables');
        }

        $order = $this->paidOrder('A3869235-B1B4-4140-A1B5-06C53066C6B8');
        $this->seedInboundWebhookSecret('pushinpay', 'test-webhook-secret', null, ['api_token' => 'tok-manual']);

        $this->call(
            'POST',
            '/webhooks/gateways/pushinpay',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($this->medCreatedPayload('A3869235-B1B4-4140-A1B5-06C53066C6B8', '218273'), JSON_THROW_ON_ERROR)
        )->assertUnauthorized();

        $row = InboundGatewayWebhook::query()->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame(401, $row->http_status);

        Http::fake([
            'api.pushinpay.com.br/api/transactions/A3869235-B1B4-4140-A1B5-06C53066C6B8/infraction' => Http::response([
                'id' => 218273,
                'transaction_id' => 'A3869235-B1B4-4140-A1B5-06C53066C6B8',
                'status' => 8,
                'status_text' => 'Aguardando instituição',
            ], 200),
        ]);

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);

        $this->actingAs($admin)
            ->from('/plataforma/webhooks')
            ->post('/plataforma/webhooks/'.$row->id.'/aceitar-med')
            ->assertRedirect('/plataforma/webhooks')
            ->assertSessionHas('success');

        $this->assertSame('disputed', $order->fresh()->status);
        $this->assertDatabaseHas('med_disputes', [
            'order_id' => $order->id,
            'cajupay_dispute_id' => 'pushinpay:218273',
            'status' => MedDispute::STATUS_OPEN,
        ]);
    }

    public function test_manual_accept_fails_closed_when_pushinpay_does_not_confirm(): void
    {
        if (! Schema::hasTable('inbound_gateway_webhooks') || ! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('inbound or med tables');
        }

        $order = $this->paidOrder('tx-manual-med-unconfirmed');
        $this->seedInboundWebhookSecret('pushinpay', 'test-webhook-secret', null, ['api_token' => 'tok-manual']);

        $this->call(
            'POST',
            '/webhooks/gateways/pushinpay',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($this->medCreatedPayload('tx-manual-med-unconfirmed', '999001'), JSON_THROW_ON_ERROR)
        )->assertUnauthorized();

        $row = InboundGatewayWebhook::query()->latest('id')->first();
        $this->assertNotNull($row);

        Http::fake([
            'api.pushinpay.com.br/api/transactions/tx-manual-med-unconfirmed/infraction' => Http::response([], 404),
            'api.pushinpay.com.br/api/infractions' => Http::response(['data' => []], 200),
        ]);

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);

        $this->actingAs($admin)
            ->from('/plataforma/webhooks')
            ->post('/plataforma/webhooks/'.$row->id.'/aceitar-med')
            ->assertRedirect('/plataforma/webhooks')
            ->assertSessionHas('error');

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame(0, MedDispute::query()->count());
    }

    public function test_seller_cannot_accept_med_webhook(): void
    {
        if (! Schema::hasTable('inbound_gateway_webhooks')) {
            $this->markTestSkipped('inbound table');
        }

        $row = InboundGatewayWebhook::query()->create([
            'gateway_slug' => 'pushinpay',
            'http_method' => 'POST',
            'path' => '/webhooks/gateways/pushinpay',
            'event' => 'med_created',
            'transaction_id' => 'tx-seller-block',
            'http_status' => 401,
            'payload' => $this->medCreatedPayload('tx-seller-block', '1'),
        ]);

        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        $this->actingAs($seller)
            ->post('/plataforma/webhooks/'.$row->id.'/aceitar-med')
            ->assertForbidden();
    }

    public function test_pushinpay_show_marks_saved_secrets_without_returning_them(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        $this->seedInboundWebhookSecret('pushinpay', 'whsec-saved', null, ['api_token' => 'tok-saved']);

        $response = $this->actingAs($admin)
            ->getJson('/plataforma/financeiro/gateways/pushinpay')
            ->assertOk()
            ->assertJsonPath('credential_values.api_token', '')
            ->assertJsonPath('credential_values.webhook_secret', '')
            ->assertJsonPath('secrets_configured.api_token', true)
            ->assertJsonPath('secrets_configured.webhook_secret', true);

        $this->assertStringNotContainsString('tok-saved', $response->getContent());
        $this->assertStringNotContainsString('whsec-saved', $response->getContent());
    }

    public function test_pushinpay_connection_test_keeps_saved_password_when_field_is_blank(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        $this->seedInboundWebhookSecret('pushinpay', 'whsec-saved', null, ['api_token' => 'tok-saved']);

        Http::fake([
            'api.pushinpay.com.br/api/transactions*' => Http::response(['data' => []], 200),
        ]);

        $this->actingAs($admin)
            ->postJson('/plataforma/financeiro/gateways/pushinpay/test', [
                'api_token' => '',
                'webhook_secret' => '',
                'sandbox' => false,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/transactions')
                && $request->hasHeader('Authorization', 'Bearer tok-saved');
        });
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
            'amount' => 19.90,
            'email' => 'buyer@test.com',
            'payment_method' => 'pix',
            'gateway' => 'pushinpay',
            'gateway_id' => $transactionId,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function medCreatedPayload(string $transactionId, string $infractionId): array
    {
        return [
            'event' => 'med_created',
            'infraction_id' => $infractionId,
            'transaction_id' => $transactionId,
            'end_to_end_id' => 'E18236120202612222356s02a7eb36e9',
            'value' => '1990',
            'status_transaction' => 'paid',
            'description' => 'Reporte fraude: transação foi contestada formalmente pelo usuário pagador',
            'infraction_created' => '2026-12-22 23:59:00',
            'automatic_defense_enabled' => '0',
            'automatic_defense_sent' => '0',
        ];
    }
}
