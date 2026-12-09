<?php

namespace Tests\Feature;

use App\Models\MetricsEvent;
use App\Models\MetricsSession;
use App\Models\Product;
use App\Models\ProductAffiliateEnrollment;
use App\Models\User;
use App\Services\MetricsTracking\MetricsCaptureService;
use App\Support\AffiliateOrderMetadata;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P1.3 — NEW-13 (metrics session_key) + R2-15 (affiliate ref ownership).
 * Dados 100% sintéticos.
 */
class P1_3MetricsAffiliateIsolationTest extends TestCase
{
    private function sellerWithProduct(array $overrides = []): array
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $product = $this->createTestProduct(array_merge([
            'tenant_id' => $seller->id,
            'price' => 50,
            'affiliate_enabled' => true,
        ], $overrides));

        return [$seller->fresh(), $product];
    }

    public function test_metrics_session_key_from_other_tenant_is_not_reused(): void
    {
        config(['metrics_tracking.enabled' => true]);
        [, $productA] = $this->sellerWithProduct();
        [, $productB] = $this->sellerWithProduct();

        $sharedKey = (string) Str::uuid();
        MetricsSession::query()->create([
            'session_key' => $sharedKey,
            'visitor_key' => (string) Str::uuid(),
            'tenant_id' => $productA->tenant_id,
            'product_id' => $productA->id,
            'first_touch_at' => now(),
            'last_touch_at' => now(),
            'events_count' => 0,
            'clicks_count' => 0,
        ]);

        $req = Request::create('/api/metrics/collect', 'POST', []);
        $returned = app(MetricsCaptureService::class)->capture($req, [
            'event_name' => MetricsEvent::PAGE_VIEW,
            'event_id' => 'p13-xtenant-'.Str::uuid(),
            'product_id' => (string) $productB->id,
            'session_key' => $sharedKey,
        ]);

        $this->assertNotEmpty($returned);
        $this->assertNotSame($sharedKey, $returned);

        $event = MetricsEvent::query()->where('event_id', 'like', 'p13-xtenant-%')->latest('id')->first()
            ?? MetricsEvent::query()->where('session_key', $returned)->latest('id')->first();
        $this->assertNotNull($event);
        $this->assertSame((int) $productB->tenant_id, (int) $event->tenant_id);
        $this->assertSame((string) $productB->id, (string) $event->product_id);

        $victim = MetricsSession::query()->where('session_key', $sharedKey)->first();
        $this->assertSame((int) $productA->tenant_id, (int) $victim->tenant_id);
        $this->assertSame((string) $productA->id, (string) $victim->product_id);
    }

    public function test_metrics_rejects_spoofed_affiliate_user_id_without_enrollment(): void
    {
        config(['metrics_tracking.enabled' => true]);
        [, $product] = $this->sellerWithProduct();
        $attacker = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);

        $req = Request::create('/api/metrics/collect', 'POST', []);
        $key = app(MetricsCaptureService::class)->capture($req, [
            'event_name' => MetricsEvent::PAGE_VIEW,
            'event_id' => 'p13-aff-'.Str::uuid(),
            'product_id' => (string) $product->id,
            'affiliate_user_id' => $attacker->id,
            'affiliate_ref' => 'bogus-ref-xyz',
        ]);

        $session = MetricsSession::query()->where('session_key', $key)->first();
        $this->assertNotNull($session);
        $this->assertNull($session->affiliate_user_id);
    }

    public function test_affiliate_sanitize_echoes_only_approved_ref(): void
    {
        [$seller, $product] = $this->sellerWithProduct();
        $affiliate = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $affiliate->forceFill(['tenant_id' => $affiliate->id])->save();

        $ref = 'ok'.Str::lower(Str::random(8));
        ProductAffiliateEnrollment::query()->create([
            'product_id' => $product->id,
            'affiliate_user_id' => $affiliate->id,
            'public_ref' => $ref,
            'status' => ProductAffiliateEnrollment::STATUS_APPROVED,
        ]);

        $this->assertSame($ref, AffiliateOrderMetadata::sanitizePublicRef($product, $ref));
        $this->assertSame('', AffiliateOrderMetadata::sanitizePublicRef($product, 'asgard-junk'));
        $this->assertSame('', AffiliateOrderMetadata::sanitizePublicRef($product, '1'));

        $disabled = $product->fresh();
        $disabled->forceFill(['affiliate_enabled' => false])->save();
        $this->assertSame('', AffiliateOrderMetadata::sanitizePublicRef($disabled->fresh(), $ref));

        // Auto-indicação do dono
        $selfRef = 'self'.Str::lower(Str::random(6));
        ProductAffiliateEnrollment::query()->create([
            'product_id' => $product->id,
            'affiliate_user_id' => $seller->id,
            'public_ref' => $selfRef,
            'status' => ProductAffiliateEnrollment::STATUS_APPROVED,
        ]);
        $product->forceFill(['affiliate_enabled' => true])->save();
        $this->assertSame('', AffiliateOrderMetadata::sanitizePublicRef($product->fresh(), $selfRef));
    }

    public function test_checkout_show_does_not_echo_arbitrary_ref(): void
    {
        $this->withoutMiddleware([
            \App\Http\Middleware\EnsureInstalled::class,
            \App\Http\Middleware\EnsureDockerSetup::class,
        ]);

        $slug = 'p13'.Str::lower(Str::random(6)); // 9 chars, dentro de [a-z0-9]{6,16}
        [, $product] = $this->sellerWithProduct([
            'checkout_slug' => $slug,
            'slug' => $slug,
            'is_active' => true,
        ]);

        $response = $this->get(route('checkout.show', ['slug' => $product->checkout_slug, 'ref' => 'asgard-arbitrary']));
        $response->assertOk();
        $html = html_entity_decode($response->getContent(), ENT_QUOTES | ENT_HTML5);
        // Prop sanitizada (URL Inertia pode ainda carregar ?ref=).
        $this->assertStringContainsString('"affiliate_ref":""', $html);
        $this->assertStringNotContainsString('"affiliate_ref":"asgard-arbitrary"', $html);
    }
}
