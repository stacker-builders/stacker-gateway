<?php

namespace Tests\Feature;

use App\Events\OrderCancelled;
use App\Events\OrderCompleted;
use App\Events\OrderRejected;
use App\Http\Middleware\EnsureInstalled;
use App\Listeners\IncrementCouponUsageOnOrderCompleted;
use App\Listeners\ReleaseCouponReservationOnOrderTerminal;
use App\Models\CheckoutSession;
use App\Models\Coupon;
use App\Models\MetricsEvent;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAffiliateEnrollment;
use App\Models\User;
use App\Services\CouponCheckoutService;
use App\Services\MetricsTracking\MetricsCaptureService;
use App\Support\AffiliateOrderMetadata;
use App\Support\CheckoutPixelAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0.4 — cupons (race/reserva), pixel BOLA, métricas multi-tenant, afiliados.
 */
class P0_4CouponPixelMetricsSecurityTest extends TestCase
{
    private function sellerWithProduct(array $productOverrides = []): array
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $product = $this->createTestProduct(array_merge([
            'tenant_id' => $seller->id,
            'price' => 100,
            'affiliate_enabled' => true,
        ], $productOverrides));

        return [$seller->fresh(), $product];
    }

    public function test_coupon_reservation_blocks_over_max_uses_and_is_idempotent_on_complete(): void
    {
        [, $product] = $this->sellerWithProduct();
        $coupon = Coupon::create([
            'tenant_id' => $product->tenant_id,
            'code' => 'P04MAX1',
            'type' => Coupon::TYPE_FIXED,
            'value' => 10,
            'max_uses' => 1,
            'used_count' => 0,
            'reserved_count' => 0,
            'is_active' => true,
        ]);
        $coupon->products()->sync([$product->id]);

        $buyer = User::factory()->create(['role' => User::ROLE_CLIENTE, 'tenant_id' => $product->tenant_id]);

        $order1 = Order::create([
            'tenant_id' => $product->tenant_id,
            'user_id' => $buyer->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 90,
            'email' => $buyer->email,
            'coupon_code' => 'P04MAX1',
            'metadata' => [],
        ]);
        $this->assertTrue(app(CouponCheckoutService::class)->reserveForOrder($order1->fresh()));
        $coupon->refresh();
        $this->assertSame(1, (int) $coupon->reserved_count);
        $this->assertSame(0, (int) $coupon->used_count);

        $order2 = Order::create([
            'tenant_id' => $product->tenant_id,
            'user_id' => $buyer->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 90,
            'email' => 'other-'.$buyer->email,
            'coupon_code' => 'P04MAX1',
            'metadata' => [],
        ]);
        $this->assertFalse(app(CouponCheckoutService::class)->reserveForOrder($order2->fresh()));
        $this->assertSame(1, (int) $coupon->fresh()->reserved_count);

        // Pagamento tardio do primeiro: consome reserva → used_count.
        $order1->forceFill(['status' => 'completed'])->save();
        app(IncrementCouponUsageOnOrderCompleted::class)->handle(new OrderCompleted($order1->fresh()));
        $coupon->refresh();
        $this->assertSame(1, (int) $coupon->used_count);
        $this->assertSame(0, (int) $coupon->reserved_count);

        app(CouponCheckoutService::class)->recordUsageFromCompletedOrder($order1->fresh());
        $this->assertSame(1, (int) $coupon->fresh()->used_count);
    }

    public function test_coupon_release_on_cancel_and_reject(): void
    {
        [, $product] = $this->sellerWithProduct();
        $coupon = Coupon::create([
            'tenant_id' => $product->tenant_id,
            'code' => 'P04REL',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 10,
            'max_uses' => 2,
            'used_count' => 0,
            'reserved_count' => 0,
            'is_active' => true,
        ]);
        $coupon->products()->sync([$product->id]);
        $buyer = User::factory()->create(['role' => User::ROLE_CLIENTE, 'tenant_id' => $product->tenant_id]);

        $order = Order::create([
            'tenant_id' => $product->tenant_id,
            'user_id' => $buyer->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 90,
            'email' => $buyer->email,
            'coupon_code' => 'P04REL',
            'metadata' => [],
        ]);
        $this->assertTrue(app(CouponCheckoutService::class)->reserveForOrder($order->fresh()));
        $this->assertSame(1, (int) $coupon->fresh()->reserved_count);

        app(ReleaseCouponReservationOnOrderTerminal::class)->handleCancelled(new OrderCancelled($order->fresh()));
        $this->assertSame(0, (int) $coupon->fresh()->reserved_count);
        $this->assertArrayNotHasKey('coupon_reserved', $order->fresh()->metadata ?? []);

        $orderB = Order::create([
            'tenant_id' => $product->tenant_id,
            'user_id' => $buyer->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 90,
            'email' => 'b-'.$buyer->email,
            'coupon_code' => 'P04REL',
            'metadata' => [],
        ]);
        $this->assertTrue(app(CouponCheckoutService::class)->reserveForOrder($orderB->fresh()));
        app(ReleaseCouponReservationOnOrderTerminal::class)->handleRejected(new OrderRejected($orderB->fresh()));
        $this->assertSame(0, (int) $coupon->fresh()->reserved_count);
    }

    public function test_coupon_from_other_tenant_rejected(): void
    {
        [, $productA] = $this->sellerWithProduct();
        [, $productB] = $this->sellerWithProduct();

        Coupon::create([
            'tenant_id' => $productA->tenant_id,
            'code' => 'OTHERTENANT',
            'type' => Coupon::TYPE_FIXED,
            'value' => 5,
            'max_uses' => 10,
            'used_count' => 0,
            'is_active' => true,
        ]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(CouponCheckoutService::class)->applyOrFail($productB, 'OTHERTENANT', 100);
    }

    public function test_pixel_ack_rejects_unbound_session_with_foreign_order(): void
    {
        $this->withoutMiddleware(EnsureInstalled::class);
        [, $product] = $this->sellerWithProduct();

        $victimSession = CheckoutSession::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'checkout_slug' => 'p04v',
            'session_token' => (string) Str::uuid(),
            'step' => CheckoutSession::STEP_CONVERTED,
            'order_id' => null,
            'customer_ip' => '127.0.0.1',
        ]);

        $attackerSession = CheckoutSession::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'checkout_slug' => 'p04a',
            'session_token' => (string) Str::uuid(),
            'step' => CheckoutSession::STEP_VISIT,
            'order_id' => null,
            'customer_ip' => '127.0.0.1',
        ]);

        $order = Order::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 50,
            'email' => 'victim-p04@example.test',
            'payment_method' => 'pix',
            'metadata' => ['checkout_session_token' => $victimSession->session_token],
        ]);

        $this->postJson('/checkout/pixel/purchase-ack', [
            'order_id' => $order->id,
            'checkout_session_token' => $attackerSession->session_token,
            'trigger_type' => 'pix',
        ])->assertStatus(403);

        $this->postJson('/checkout/pixel/purchase-ack', [
            'order_id' => $order->id,
            'checkout_session_token' => $victimSession->session_token,
            'trigger_type' => 'pix',
        ])->assertOk()->assertJson(['ok' => true]);
    }

    public function test_meta_tracking_purchase_rejects_order_id_null_bola(): void
    {
        $this->withoutMiddleware(EnsureInstalled::class);
        Http::fake();
        [, $product] = $this->sellerWithProduct();

        $session = CheckoutSession::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'checkout_slug' => 'p04m',
            'session_token' => (string) Str::uuid(),
            'step' => CheckoutSession::STEP_VISIT,
            'order_id' => null,
            'customer_ip' => '127.0.0.1',
        ]);

        $foreign = Order::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 99,
            'email' => 'foreign-p04@example.test',
            'metadata' => ['checkout_session_token' => (string) Str::uuid()],
        ]);

        $this->postJson('/checkout/pixel/events', [
            'checkout_session_token' => $session->session_token,
            'event_name' => 'Purchase',
            'event_id' => 'order:'.$foreign->id,
            'order_id' => $foreign->id,
        ])->assertStatus(403);

        // Eventos pré-compra sem order_id continuam ok.
        $this->postJson('/checkout/pixel/events', [
            'checkout_session_token' => $session->session_token,
            'event_name' => 'PageView',
            'event_id' => 'pv-'.Str::uuid(),
        ])->assertOk();
    }

    public function test_checkout_pixel_access_helper_requires_metadata_token_when_unbound(): void
    {
        [, $product] = $this->sellerWithProduct();
        $session = CheckoutSession::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'checkout_slug' => 'p04h',
            'session_token' => 'tok-a',
            'step' => CheckoutSession::STEP_VISIT,
            'order_id' => null,
        ]);
        $order = Order::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 10,
            'email' => 'x@example.test',
            'metadata' => [],
        ]);
        $this->assertFalse(CheckoutPixelAccess::sessionOwnsOrder($session, $order));
        $order->forceFill(['metadata' => ['checkout_session_token' => 'tok-a']])->save();
        $this->assertTrue(CheckoutPixelAccess::sessionOwnsOrder($session, $order->fresh()));
    }

    public function test_metrics_collect_ignores_spoofed_tenant_and_foreign_order(): void
    {
        [, $product] = $this->sellerWithProduct();
        [, $other] = $this->sellerWithProduct();

        $foreignOrder = Order::create([
            'tenant_id' => $other->tenant_id,
            'product_id' => $other->id,
            'status' => 'completed',
            'amount' => 10,
            'email' => 'o@example.test',
        ]);

        config(['metrics_tracking.enabled' => true]);

        $req = Request::create('/api/metrics/collect', 'POST', []);
        $key = app(MetricsCaptureService::class)->capture($req, [
            'event_name' => MetricsEvent::PAGE_VIEW,
            'event_id' => 'p04-metrics-'.Str::uuid(),
            'product_id' => (string) $product->id,
            'tenant_id' => (int) $other->tenant_id, // spoof
            'order_id' => $foreignOrder->id,
        ]);
        $this->assertNotEmpty($key);

        $event = MetricsEvent::query()->where('session_key', $key)->latest('id')->first();
        $this->assertNotNull($event);
        $this->assertSame((int) $product->tenant_id, (int) $event->tenant_id);
        $this->assertNull($event->order_id);
    }

    public function test_metrics_filter_rejects_cross_tenant_product_id(): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $own = $this->createTestProduct(['tenant_id' => $seller->id]);
        $foreign = $this->createTestProduct(['tenant_id' => $seller->id + 9999]);

        $analytics = app(\App\Services\MetricsTracking\MetricsAnalyticsService::class);
        $req = Request::create('/metricas', 'GET', ['product_id' => (string) $foreign->id]);
        $filters = $analytics->filtersFromRequest($req, (int) $seller->id);
        $this->assertSame('__none__', $filters['product_id']);

        $reqOk = Request::create('/metricas', 'GET', ['product_id' => (string) $own->id]);
        $filtersOk = $analytics->filtersFromRequest($reqOk, (int) $seller->id);
        $this->assertSame((string) $own->id, $filtersOk['product_id']);
    }

    public function test_affiliate_attribution_requires_approved_enrollment_and_blocks_self(): void
    {
        [$seller, $product] = $this->sellerWithProduct();
        $affiliate = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $affiliate->forceFill(['tenant_id' => $affiliate->id])->save();

        $ref = 'ref'.Str::lower(Str::random(8));
        ProductAffiliateEnrollment::query()->create([
            'product_id' => $product->id,
            'affiliate_user_id' => $affiliate->id,
            'public_ref' => $ref,
            'status' => ProductAffiliateEnrollment::STATUS_APPROVED,
        ]);

        $meta = AffiliateOrderMetadata::merge([], $product, $ref);
        $this->assertSame($affiliate->id, $meta['affiliate_user_id'] ?? null);

        // Auto-indicação do dono do produto bloqueada.
        $selfEnroll = ProductAffiliateEnrollment::query()->create([
            'product_id' => $product->id,
            'affiliate_user_id' => $seller->id,
            'public_ref' => 'self'.Str::lower(Str::random(6)),
            'status' => ProductAffiliateEnrollment::STATUS_APPROVED,
        ]);
        $blocked = AffiliateOrderMetadata::merge([], $product, $selfEnroll->public_ref);
        $this->assertArrayNotHasKey('affiliate_user_id', $blocked);

        $bogus = AffiliateOrderMetadata::merge([], $product, 'no-such-ref');
        $this->assertArrayNotHasKey('affiliate_enrollment_id', $bogus);
    }

    public function test_same_pixel_id_allowed_on_multiple_products_same_tenant(): void
    {
        [$seller, $p1] = $this->sellerWithProduct();
        $p2 = $this->createTestProduct(['tenant_id' => $seller->id, 'price' => 20]);
        $pixel = '123456789012345';
        $p1->forceFill(['checkout_config' => array_merge($p1->checkout_config ?? [], ['meta_pixel_id' => $pixel])])->save();
        $p2->forceFill(['checkout_config' => array_merge($p2->checkout_config ?? [], ['meta_pixel_id' => $pixel])])->save();

        $this->assertSame($pixel, $p1->fresh()->checkout_config['meta_pixel_id'] ?? null);
        $this->assertSame($pixel, $p2->fresh()->checkout_config['meta_pixel_id'] ?? null);
    }
}
