<?php

namespace Tests\Feature;

use App\Models\ApiApplication;
use App\Models\ApiCheckoutSession;
use App\Models\CheckoutSession;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\CheckoutEmbed;
use App\Support\CheckoutThankYouAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class CheckoutThankYouAuthorizationTest extends TestCase
{
    private int $slugSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function uniqueSlug(string $prefix = 'tya'): string
    {
        $this->slugSeq++;

        return $prefix.substr(md5((string) $this->slugSeq.microtime(true).Str::random(4)), 0, 8);
    }

    private function makeOrder(array $overrides = [], array $productOverrides = []): Order
    {
        User::factory()->create(['role' => User::ROLE_INFOPRODUTOR, 'tenant_id' => (int) ($overrides['tenant_id'] ?? 1)]);
        $slug = $this->uniqueSlug();
        $type = $productOverrides['type'] ?? Product::TYPE_LINK;
        $product = $this->createTestProduct(array_merge([
            'tenant_id' => (int) ($overrides['tenant_id'] ?? 1),
            'type' => $type,
            'checkout_slug' => $slug,
            'checkout_config' => [
                'deliverable_link' => 'https://conteudo.exemplo.test/curso',
            ],
        ], $productOverrides));

        $buyer = User::factory()->create([
            'email' => 'buyer-'.$slug.'@example.test',
            'tenant_id' => (int) ($overrides['tenant_id'] ?? 1),
            'name' => 'Buyer Synthetic',
        ]);

        return Order::create(array_merge([
            'tenant_id' => (int) ($overrides['tenant_id'] ?? 1),
            'user_id' => $buyer->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 49.9,
            'email' => 'buyer-'.$slug.'@example.test',
            'phone' => '11999990000',
            'is_renewal' => false,
        ], $overrides));
    }

    private function bindSession(Order $order, ?string $token = null, array $overrides = []): CheckoutSession
    {
        return CheckoutSession::create(array_merge([
            'tenant_id' => $order->tenant_id,
            'product_id' => $order->product_id,
            'checkout_slug' => (string) ($order->product?->checkout_slug ?: 'tyauthx'),
            'session_token' => $token ?: (string) Str::uuid(),
            'step' => CheckoutSession::STEP_CONVERTED,
            'customer_ip' => '127.0.0.1',
            'order_id' => $order->id,
        ], $overrides));
    }

    private function assertUnauthorizedThankYou($response): void
    {
        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Checkout/ThankYou')
            ->where('order_id', null)
            ->where('purchase_confirmed', false)
            ->where('checkout_session_token', '')
            ->where('customer_email', null)
            ->where('customer_phone', null)
            ->where('customer_name', null)
            ->where('order_amount', 0)
            ->where('show_button', false)
            ->where('redirect_url', fn ($url) => ! str_contains((string) $url, '/a/')
                && ! str_contains((string) $url, 'conteudo.exemplo.test'))
        );
    }

    public function test_anonymous_order_id_alone_does_not_expose_private_data(): void
    {
        $order = $this->makeOrder();
        $this->bindSession($order);

        $response = $this->get('/checkout/obrigado?order_id='.$order->id);
        $response->assertHeader('Cache-Control');
        $this->assertStringContainsString('no-store', strtolower((string) $response->headers->get('Cache-Control')));
        $this->assertStringContainsString('SAMEORIGIN', (string) $response->headers->get('X-Frame-Options'));
        $this->assertUnauthorizedThankYou($response);
    }

    public function test_valid_checkout_session_token_authorizes_buyer_props(): void
    {
        $order = $this->makeOrder();
        $session = $this->bindSession($order);

        $response = $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$session->session_token);

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Checkout/ThankYou')
            ->where('order_id', $order->id)
            ->where('purchase_confirmed', true)
            ->where('checkout_session_token', $session->session_token)
            ->where('customer_email', $order->email)
            ->where('order_amount', 49.9)
        );
    }

    public function test_token_from_other_order_is_rejected(): void
    {
        $orderA = $this->makeOrder();
        $orderB = $this->makeOrder();
        $sessionB = $this->bindSession($orderB);

        $this->assertUnauthorizedThankYou(
            $this->get('/checkout/obrigado?order_id='.$orderA->id.'&checkout_session_token='.$sessionB->session_token)
        );
    }

    public function test_unbound_session_for_same_product_is_rejected(): void
    {
        $order = $this->makeOrder();
        $unbound = CheckoutSession::create([
            'tenant_id' => $order->tenant_id,
            'product_id' => $order->product_id,
            'checkout_slug' => (string) $order->product->checkout_slug,
            'session_token' => (string) Str::uuid(),
            'step' => CheckoutSession::STEP_VISIT,
            'customer_ip' => '127.0.0.1',
            'order_id' => null,
        ]);

        $this->assertUnauthorizedThankYou(
            $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$unbound->session_token)
        );
    }

    public function test_null_tenant_session_cannot_authorize_tenant_order(): void
    {
        $order = $this->makeOrder(['tenant_id' => 7]);
        $session = $this->bindSession($order, null, ['tenant_id' => null]);

        $this->assertUnauthorizedThankYou(
            $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$session->session_token)
        );
    }

    public function test_cross_tenant_session_is_rejected(): void
    {
        $order = $this->makeOrder(['tenant_id' => 3]);
        $session = $this->bindSession($order, null, ['tenant_id' => 9]);

        $this->assertUnauthorizedThankYou(
            $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$session->session_token)
        );
    }

    public function test_wrong_product_session_is_rejected(): void
    {
        $order = $this->makeOrder();
        $otherProduct = $this->createTestProduct([
            'tenant_id' => $order->tenant_id,
            'checkout_slug' => $this->uniqueSlug('oth'),
        ]);
        $session = $this->bindSession($order, null, ['product_id' => $otherProduct->id]);

        $this->assertUnauthorizedThankYou(
            $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$session->session_token)
        );
    }

    public function test_short_token_is_rejected(): void
    {
        $order = $this->makeOrder();
        $this->bindSession($order, 'short-token-value'); // still stored, but query uses truncated
        $this->assertUnauthorizedThankYou(
            $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token=short')
        );
    }

    public function test_signed_thank_you_url_authorizes_and_expires(): void
    {
        // Signature-only possession (no CST in DB) so expiry is decisive.
        $order = $this->makeOrder();
        $signed = CheckoutThankYouAccess::webUrl($order, ['next' => 'login']);
        $this->assertStringNotContainsString('checkout_session_token=', $signed);

        $this->get($signed)->assertOk()->assertInertia(fn ($page) => $page
            ->where('order_id', $order->id)
            ->where('purchase_confirmed', true)
        );

        $this->assertUnauthorizedThankYou($this->get('/checkout/obrigado?order_id='.$order->id));

        Carbon::setTestNow(now()->addHours(49));
        $this->assertUnauthorizedThankYou($this->get($signed));
        Carbon::setTestNow();
    }

    public function test_tampered_signed_url_is_rejected(): void
    {
        $orderA = $this->makeOrder();
        $orderB = $this->makeOrder();
        $this->bindSession($orderA);
        $this->bindSession($orderB);
        $signed = CheckoutThankYouAccess::webUrl($orderA, ['next' => 'login']);
        $tampered = preg_replace('/order_id=\d+/', 'order_id='.$orderB->id, $signed);

        $this->assertUnauthorizedThankYou($this->get($tampered));
    }

    public function test_relative_signature_is_host_agnostic_for_white_label_domains(): void
    {
        $order = $this->makeOrder();
        $this->bindSession($order);
        $signed = CheckoutThankYouAccess::webUrl($order);
        $parts = parse_url($signed);
        $pathQuery = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        $request = Request::create('https://loja-wl.exemplo.test'.$pathQuery, 'GET');
        $this->assertTrue(CheckoutThankYouAccess::authorizeWeb($request, $order));
    }

    public function test_pending_and_rejected_orders_do_not_expose_access_links_even_when_authorized(): void
    {
        foreach (['pending', 'rejected', 'cancelled'] as $status) {
            $order = $this->makeOrder(['status' => $status]);
            $session = $this->bindSession($order);
            $response = $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$session->session_token);
            $response->assertOk();
            $response->assertInertia(fn ($page) => $page
                ->where('order_id', $order->id)
                ->where('purchase_confirmed', false)
                ->where('show_button', false)
                ->where('redirect_url', fn ($url) => ! str_contains((string) $url, '/a/'))
            );
        }
    }

    public function test_member_area_and_telegram_product_types_authorized_paths(): void
    {
        foreach ([Product::TYPE_AREA_MEMBROS, Product::TYPE_TELEGRAM] as $type) {
            $order = $this->makeOrder(['status' => 'completed'], ['type' => $type]);
            $session = $this->bindSession($order);
            $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$session->session_token)
                ->assertOk()
                ->assertInertia(fn ($page) => $page->where('order_id', $order->id)->where('purchase_confirmed', true));
        }
    }

    public function test_api_checkout_thank_you_requires_possession(): void
    {
        User::factory()->create(['role' => User::ROLE_INFOPRODUTOR, 'tenant_id' => 11]);
        $secret = ApiApplication::generateSecretKey();
        $app = ApiApplication::create([
            'tenant_id' => 11,
            'name' => 'API TY',
            'slug' => ApiApplication::generateUniqueSlug(11, 'API TY'),
            'api_key_hash' => ApiApplication::hashApiKey('legacy-ty'),
            'public_key' => ApiApplication::generatePublicKey(),
            'secret_key_hash' => ApiApplication::hashSecretKey($secret),
            'secret_encrypted' => ApiApplication::encryptSecretForStorage($secret),
            'payment_gateways' => ApiApplication::defaultPaymentGateways(),
            'default_return_url' => 'https://merchant.exemplo.test/retorno',
            'allowed_ips' => [],
            'is_active' => true,
        ]);
        $product = $this->createTestProduct(['tenant_id' => 11, 'checkout_slug' => $this->uniqueSlug('api')]);
        $apiSession = ApiCheckoutSession::create([
            'api_application_id' => $app->id,
            'tenant_id' => 11,
            'session_token' => (string) Str::uuid(),
            'customer' => ['email' => 'api-buyer@example.test', 'name' => 'API Buyer'],
            'amount' => 20,
            'currency' => 'BRL',
            'product_id' => $product->id,
            'return_url' => 'https://merchant.exemplo.test/retorno',
            'expires_at' => now()->addHour(),
        ]);
        $order = Order::create([
            'tenant_id' => 11,
            'user_id' => null,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 20,
            'email' => 'api-buyer@example.test',
            'is_renewal' => false,
            'api_application_id' => $app->id,
            'api_checkout_session_id' => $apiSession->id,
        ]);
        $apiSession->update(['order_id' => $order->id]);

        $this->get('/api-checkout/obrigado?order_id='.$order->id)
            ->assertRedirect('/');

        $this->get('/api-checkout/obrigado?order_id='.$order->id.'&token='.$apiSession->session_token)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('ApiCheckout/ThankYou')
                ->where('order_id', $order->id)
                ->where('return_url', 'https://merchant.exemplo.test/retorno')
            );

        $signed = CheckoutThankYouAccess::apiUrl($order);
        $this->get($signed)->assertOk()->assertInertia(fn ($page) => $page->where('order_id', $order->id));
    }

    public function test_thank_you_is_not_embeddable_but_checkout_pix_remains_embeddable(): void
    {
        $this->assertFalse(CheckoutEmbed::isEmbeddableRequest(Request::create('/checkout/obrigado', 'GET')));
        $this->assertFalse(CheckoutEmbed::isEmbeddableRequest(Request::create('/api-checkout/obrigado', 'GET')));
        $this->assertTrue(CheckoutEmbed::isEmbeddableRequest(Request::create('/checkout/pix', 'GET')));
        $this->assertTrue(CheckoutEmbed::isEmbeddableRequest(Request::create('/c/abc123xy', 'GET')));
    }

    public function test_thank_you_routes_use_dedicated_throttle_middleware(): void
    {
        $web = app('router')->getRoutes()->getByName('checkout.thank-you');
        $api = app('router')->getRoutes()->getByName('api-checkout.thank-you');
        $this->assertContains('throttle:checkout-thank-you', $web->gatherMiddleware());
        $this->assertContains('throttle:checkout-thank-you', $api->gatherMiddleware());
    }

    public function test_signed_web_url_omits_cst_but_session_keeps_high_entropy(): void
    {
        $order = $this->makeOrder();
        $session = $this->bindSession($order);
        $url = CheckoutThankYouAccess::webUrl($order, ['next' => 'member-area']);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('expires=', $url);
        $this->assertStringNotContainsString('checkout_session_token=', $url);
        $this->assertGreaterThanOrEqual(32, strlen($session->session_token));

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->where('order_id', $order->id)
            ->where('purchase_confirmed', true)
        );
    }

    public function test_expired_checkout_session_token_is_rejected(): void
    {
        $order = $this->makeOrder();
        $session = $this->bindSession($order);

        Carbon::setTestNow(now()->addHours(49));
        $this->assertUnauthorizedThankYou(
            $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$session->session_token)
        );
        Carbon::setTestNow();
    }

    public function test_cst_within_ttl_still_authorizes_without_signature(): void
    {
        $order = $this->makeOrder();
        $session = $this->bindSession($order);

        Carbon::setTestNow(now()->addHours(24));
        $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$session->session_token)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('order_id', $order->id)
                ->where('purchase_confirmed', true)
            );
        Carbon::setTestNow();
    }

    public function test_unauthorized_inertia_json_variant_also_strips_secrets(): void
    {
        $order = $this->makeOrder();
        $this->bindSession($order);

        // Harness: com public/build presente o middleware Inertia exige X-Inertia-Version
        // compatível; 409 sem essa header é ambiental (asset versioning), não regressão de posse.
        $inertia = app(\App\Http\Middleware\HandleInertiaRequests::class);
        $version = $inertia->version(request());
        $response = $this->withHeaders(array_filter([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'text/html, application/xhtml+xml',
        ], fn ($v) => $v !== null && $v !== ''))->get('/checkout/obrigado?order_id='.$order->id);

        $response->assertOk();
        $payload = $response->json();
        $props = $payload['props'] ?? [];
        $this->assertNull($props['order_id'] ?? null);
        $this->assertSame('', $props['checkout_session_token'] ?? 'missing');
        $this->assertNull($props['customer_email'] ?? null);
        $this->assertFalse((bool) ($props['purchase_confirmed'] ?? true));
        $this->assertStringNotContainsString('/a/', (string) ($props['redirect_url'] ?? ''));
    }

    public function test_thank_you_response_sets_referrer_and_no_store_headers(): void
    {
        $order = $this->makeOrder();
        $session = $this->bindSession($order);

        $response = $this->get('/checkout/obrigado?order_id='.$order->id.'&checkout_session_token='.$session->session_token);
        $response->assertOk();
        $this->assertStringContainsString('no-store', strtolower((string) $response->headers->get('Cache-Control')));
        $this->assertSame('strict-origin-when-cross-origin', (string) $response->headers->get('Referrer-Policy'));
        $this->assertSame('SAMEORIGIN', (string) $response->headers->get('X-Frame-Options'));
    }

    public function test_upsell_controller_thank_you_url_is_signed_and_order_bound(): void
    {
        $order = $this->makeOrder();
        $this->bindSession($order);
        $controller = app(\App\Http\Controllers\UpsellController::class);
        $method = new \ReflectionMethod($controller, 'getThankYouUrl');
        $method->setAccessible(true);
        $url = (string) $method->invoke($controller, $order);

        $this->assertStringContainsString('/checkout/obrigado?', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('order_id='.$order->id, $url);
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('order_id', $order->id));
    }

    public function test_api_checkout_rejects_foreign_token_and_short_token(): void
    {
        User::factory()->create(['role' => User::ROLE_INFOPRODUTOR, 'tenant_id' => 21]);
        $secret = ApiApplication::generateSecretKey();
        $app = ApiApplication::create([
            'tenant_id' => 21,
            'name' => 'API TY2',
            'slug' => ApiApplication::generateUniqueSlug(21, 'API TY2'),
            'api_key_hash' => ApiApplication::hashApiKey('legacy-ty2'),
            'public_key' => ApiApplication::generatePublicKey(),
            'secret_key_hash' => ApiApplication::hashSecretKey($secret),
            'secret_encrypted' => ApiApplication::encryptSecretForStorage($secret),
            'payment_gateways' => ApiApplication::defaultPaymentGateways(),
            'default_return_url' => 'https://merchant.exemplo.test/retorno',
            'allowed_ips' => [],
            'is_active' => true,
        ]);
        $product = $this->createTestProduct(['tenant_id' => 21, 'checkout_slug' => $this->uniqueSlug('ap2')]);
        $apiSession = ApiCheckoutSession::create([
            'api_application_id' => $app->id,
            'tenant_id' => 21,
            'session_token' => (string) Str::uuid(),
            'customer' => ['email' => 'api2@example.test', 'name' => 'API2'],
            'amount' => 15,
            'currency' => 'BRL',
            'product_id' => $product->id,
            'return_url' => 'https://merchant.exemplo.test/retorno',
            'expires_at' => now()->addHour(),
        ]);
        $order = Order::create([
            'tenant_id' => 21,
            'user_id' => null,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 15,
            'email' => 'api2@example.test',
            'is_renewal' => false,
            'api_application_id' => $app->id,
            'api_checkout_session_id' => $apiSession->id,
        ]);
        $apiSession->update(['order_id' => $order->id]);

        $this->get('/api-checkout/obrigado?order_id='.$order->id.'&token=short')
            ->assertRedirect('/');
        $this->get('/api-checkout/obrigado?order_id='.$order->id.'&token='.(string) Str::uuid())
            ->assertRedirect('/');
    }

    public function test_checkout_thank_you_rate_limiter_is_registered(): void
    {
        $limiter = app(\Illuminate\Cache\RateLimiter::class);
        $this->assertNotNull($limiter->limiter('checkout-thank-you'));
    }
}
