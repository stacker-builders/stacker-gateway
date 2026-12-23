<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Jobs\ProcessPaymentWebhook;
use App\Models\ApiApplication;
use App\Models\GatewayCredential;
use App\Models\Order;
use App\Models\User;
use App\Services\PixGoAccess;
use App\Support\ApiScopes;
use App\Support\PaymentWebhookDispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PendingPixGatewayPollTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
        ]);
    }

    public function test_checkout_confirm_refresh_completes_pushinpay_even_with_pending_cache(): void
    {
        Cache::flush();
        $this->seedPushinPayCredential();

        $user = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createTestProduct(['tenant_id' => 1]);
        $transactionId = 'pushin-poll-1';

        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 19.90,
            'email' => 'buyer@test.com',
            'gateway' => 'pushinpay',
            'gateway_id' => $transactionId,
            'payment_method' => 'pix',
        ]);

        Http::fake([
            'api.pushinpay.com.br/api/transactions/'.$transactionId => Http::sequence()
                ->push(['id' => $transactionId, 'status' => 'created'], 200)
                ->push(['id' => $transactionId, 'status' => 'paid'], 200),
        ]);

        $token = 'pp-poll-'.str_repeat('a', 24);
        session()->put('pix_display.'.$token, ['order_id' => $order->id]);

        $this->getJson('/checkout/order-status?token='.$token)
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $this->getJson('/checkout/order-status?token='.$token)
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $this->getJson('/checkout/order-status?token='.$token.'&refresh=1')
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $this->assertSame('completed', $order->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_pixgo_confirm_refresh_completes_pushinpay_even_with_pending_cache(): void
    {
        Cache::flush();
        PixGoAccess::setEnabled(true);
        $this->seedPushinPayCredential();

        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill([
            'tenant_id' => $seller->id,
            'kyc_status' => User::KYC_APPROVED,
            'account_status' => 'approved',
        ])->save();
        $product = $this->createTestProduct(['tenant_id' => $seller->id]);
        $transactionId = 'pushin-pixgo-1';

        $order = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 19.90,
            'email' => 'buyer@test.com',
            'gateway' => 'pushinpay',
            'gateway_id' => $transactionId,
            'payment_method' => 'pix',
            'metadata' => ['source' => 'pixgo'],
        ]);

        Http::fake([
            'api.pushinpay.com.br/api/transactions/'.$transactionId => Http::sequence()
                ->push(['id' => $transactionId, 'status' => 'created'], 200)
                ->push(['id' => $transactionId, 'status' => 'paid'], 200),
        ]);

        $token = 'pixgo-poll-token';
        Cache::put('pixgo.charge.'.$token, [
            'order_id' => $order->id,
            'tenant_id' => $seller->id,
        ], now()->addHour());

        $this->actingAs($seller)
            ->getJson('/pixgo/status?token='.$token)
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $this->actingAs($seller)
            ->getJson('/pixgo/status?token='.$token.'&refresh=1')
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $this->assertSame('completed', $order->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_vakinha_confirm_refresh_completes_pushinpay_even_with_pending_cache(): void
    {
        Cache::flush();
        $this->seedPushinPayCredential();

        $user = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createTestProduct(['tenant_id' => 1]);
        $transactionId = 'pushin-vakinha-1';

        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 10,
            'email' => 'donor@test.com',
            'gateway' => 'pushinpay',
            'gateway_id' => $transactionId,
            'payment_method' => 'pix',
            'metadata' => ['source' => 'vakinha'],
        ]);

        Http::fake([
            'api.pushinpay.com.br/api/transactions/'.$transactionId => Http::sequence()
                ->push(['id' => $transactionId, 'status' => 'created'], 200)
                ->push(['id' => $transactionId, 'status' => 'paid'], 200),
        ]);

        $token = 'vakinha-poll-token';
        Cache::put('vakinha.donation.'.$token, [
            'order_id' => $order->id,
            'campaign_id' => 1,
            'slug' => 'campanha-teste',
        ], now()->addHour());

        $this->getJson('/vakinha/status?token='.$token)
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $this->getJson('/vakinha/status?token='.$token.'&refresh=1')
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $this->assertSame('completed', $order->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_checkout_poll_completes_okto_order_without_webhook(): void
    {
        $this->seedOktoCredential();

        $user = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createTestProduct(['tenant_id' => 1]);

        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 13,
            'email' => 'buyer@test.com',
            'gateway' => 'okto',
            'gateway_id' => 'okto-poll-1',
            'payment_method' => 'pix',
        ]);

        Http::fake([
            'demo-pix.oktopay.eu/transactions/status' => Http::response([
                'id' => 'okto-poll-1',
                'status' => 'paid',
                'type' => 'deposit',
            ], 200),
        ]);

        $token = 'okto-poll-'.str_repeat('b', 24);
        session()->put('pix_display.'.$token, ['order_id' => $order->id]);

        $this->getJson('/checkout/order-status?token='.$token)
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_api_payment_show_consults_okto_when_order_is_pending(): void
    {
        $this->seedOktoCredential();

        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $api = $this->createApiApp((int) $seller->id);
        $product = $this->createTestProduct(['tenant_id' => $seller->id]);

        $order = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 25,
            'email' => 'api@test.com',
            'gateway' => 'okto',
            'gateway_id' => 'okto-api-1',
            'payment_method' => 'pix',
            'api_application_id' => $api['app']->id,
        ]);

        Http::fake([
            'demo-pix.oktopay.eu/transactions/status' => Http::response([
                'id' => 'okto-api-1',
                'status' => 'paid',
                'type' => 'deposit',
            ], 200),
        ]);

        $this->withHeaders([
            'X-Public-Key' => $api['public'],
            'X-Secret-Key' => $api['secret'],
        ])->getJson('/api/v1/payments/'.$order->id)
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_okto_and_pushinpay_webhooks_are_processed_immediately(): void
    {
        config([
            'queue.default' => 'database',
            'getfy.api.inbound_webhooks_async' => true,
        ]);

        $this->seedOktoCredential();
        $user = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createTestProduct(['tenant_id' => 1]);
        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 13,
            'email' => 'buyer@test.com',
            'gateway' => 'okto',
            'gateway_id' => 'okto-sync-1',
            'payment_method' => 'pix',
        ]);

        Http::fake([
            'demo-pix.oktopay.eu/transactions/status' => Http::response([
                'id' => 'okto-sync-1',
                'status' => 'paid',
                'type' => 'deposit',
            ], 200),
        ]);

        PaymentWebhookDispatcher::dispatch('okto', 'okto-sync-1', 'order.paid', 'paid', [
            'Invoice' => ['id' => 'okto-sync-1', 'status' => 'paid'],
        ]);

        $this->assertSame('completed', $order->fresh()->status);

        Queue::fake();
        PaymentWebhookDispatcher::dispatch('woovi', 'woovi-async-1', 'order.paid', 'paid', []);
        Queue::assertPushed(ProcessPaymentWebhook::class);
    }

    private function seedPushinPayCredential(): void
    {
        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'pushinpay',
        ]);
        $cred->is_connected = true;
        $cred->setEncryptedCredentials([
            'api_token' => 'tok',
            'sandbox' => false,
        ]);
        $cred->save();
    }

    private function seedOktoCredential(): void
    {
        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'okto',
        ]);
        $cred->is_connected = true;
        $cred->setEncryptedCredentials([
            'access_token' => 'okto-token-test',
            'sandbox' => true,
        ]);
        $cred->save();
    }

    /**
     * @return array{app: ApiApplication, public: string, secret: string}
     */
    private function createApiApp(int $tenantId): array
    {
        $public = ApiApplication::generatePublicKey();
        $secret = ApiApplication::generateSecretKey();

        $app = ApiApplication::create([
            'tenant_id' => $tenantId,
            'name' => 'API App',
            'slug' => ApiApplication::generateUniqueSlug($tenantId, 'API App'),
            'api_key_hash' => ApiApplication::hashApiKey('legacy-poll-key'),
            'legacy_api_key_sha256' => hash('sha256', 'legacy-poll-key'),
            'public_key' => $public,
            'secret_key_hash' => ApiApplication::hashSecretKey($secret),
            'payment_gateways' => ApiApplication::defaultPaymentGateways(),
            'allowed_ips' => [],
            'is_active' => true,
            'is_legacy' => true,
            'scopes' => ApiScopes::legacyDefaults(),
        ]);

        return ['app' => $app, 'public' => $public, 'secret' => $secret];
    }
}
