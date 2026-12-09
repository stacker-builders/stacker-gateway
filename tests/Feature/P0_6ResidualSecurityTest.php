<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Models\Coupon;
use App\Models\GatewayCredential;
use App\Models\Order;
use App\Models\User;
use App\Services\CouponCheckoutService;
use App\Support\GatewayWebhookEventDedup;
use App\Support\InstallerGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0.6 — residuais: installer token/cookie, criar-admin, PushinPay UI, cupom rollback, dedup begin/complete.
 */
class P0_6ResidualSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureInstalled::class);
        Cache::flush();
        $dedupDir = storage_path('app/private/webhook-dedup');
        if (is_dir($dedupDir)) {
            foreach (File::files($dedupDir) as $file) {
                @unlink($file->getPathname());
            }
        }
    }

    public function test_pushinpay_is_in_platform_acquirer_slugs_and_spacepag_remains_hidden(): void
    {
        $slugs = config('gateways.platform_acquirer_slugs', []);
        $this->assertContains('pushinpay', $slugs);
        $this->assertNotContains('spacepag', $slugs);
        $this->assertContains('webhook_secret', collect(config('gateways.gateways.pushinpay.credential_keys'))->pluck('key')->all());
    }

    public function test_pushinpay_gateway_show_masks_secrets_for_admin(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        $cred = new GatewayCredential([
            'tenant_id' => null,
            'gateway_slug' => 'pushinpay',
            'is_connected' => true,
            'is_enabled' => true,
        ]);
        $cred->setEncryptedCredentials([
            'api_token' => 'tok-real-p06',
            'webhook_secret' => 'whsec-real-p06',
        ]);
        $cred->save();

        $resp = $this->actingAs($admin)->getJson(route('plataforma.financeiro.gateways.show', 'pushinpay'));
        $resp->assertOk();
        $json = $resp->json();
        $values = $json['credentials'] ?? $json['credential_values'] ?? [];
        $blob = json_encode($json);
        $this->assertStringNotContainsString('whsec-real-p06', $blob);
        $this->assertStringNotContainsString('tok-real-p06', $blob);
        if (isset($values['webhook_secret'])) {
            $this->assertSame('', $values['webhook_secret']);
        }
    }

    public function test_installer_guard_rejects_empty_and_invalid_tokens(): void
    {
        $this->assertFalse(InstallerGuard::assertTokenValid(null));
        $this->assertFalse(InstallerGuard::assertTokenValid(''));
        $this->assertFalse(InstallerGuard::assertAdminBootstrapValid(null));
        $this->assertFalse(InstallerGuard::assertAdminBootstrapValid(''));
    }

    public function test_installer_route_status_matches_app_installed_state(): void
    {
        $installed = InstallerGuard::isAppInstalled();
        $response = $this->get('/install');
        if ($installed) {
            // Pode 404 (EnsureInstallerAccess) ou 302 para /.
            $this->assertContains($response->status(), [302, 404]);
        } else {
            $this->assertContains($response->status(), [200, 302]);
        }
        $this->assertNotEquals(500, $response->status());
    }

    public function test_create_first_admin_rejected_without_bootstrap_when_users_empty(): void
    {
        $this->assertSame(0, User::query()->count());
        $this->get('/criar-admin')->assertForbidden();
        $this->post('/criar-admin', [
            'name' => 'Evil',
            'email' => 'evil-p06@example.test',
            'password' => 'Password1!',
            'password_confirmation' => 'Password1!',
        ])->assertForbidden();
        $this->assertSame(0, User::query()->count());
    }

    public function test_create_first_admin_succeeds_with_bootstrap_cookie(): void
    {
        $this->assertSame(0, User::query()->count());
        $token = InstallerGuard::ensureAdminBootstrapToken();
        $this->withCredentials()
            ->withUnencryptedCookie(InstallerGuard::COOKIE_ADMIN_BOOTSTRAP, $token)
            ->post('/criar-admin', [
                'name' => 'Admin P06',
                'email' => 'admin-p06@example.test',
                'password' => 'Password1!',
                'password_confirmation' => 'Password1!',
            ])
            ->assertRedirect();
        $this->assertSame(1, User::query()->count());
        $this->assertSame('', InstallerGuard::expectedAdminBootstrapToken());
    }

    public function test_create_first_admin_succeeds_with_installer_token_header_for_agent(): void
    {
        User::query()->delete();
        $installToken = 'agent-install-'.bin2hex(random_bytes(8));
        File::put(base_path('.install-token'), $installToken."\n");
        try {
            $this->withHeader('X-Installer-Token', $installToken)
                ->post('/criar-admin', [
                    'name' => 'Agent Admin',
                    'email' => 'agent-admin-p06@example.test',
                    'password' => 'Password1!',
                    'password_confirmation' => 'Password1!',
                ])
                ->assertRedirect();
            $this->assertDatabaseHas('users', ['email' => 'agent-admin-p06@example.test']);
        } finally {
            @unlink(base_path('.install-token'));
        }
    }

    public function test_coupon_reservation_released_on_order_delete_rollback(): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $product = $this->createTestProduct(['tenant_id' => $seller->id, 'price' => 100]);
        $coupon = Coupon::create([
            'tenant_id' => $product->tenant_id,
            'code' => 'P06RB1',
            'type' => Coupon::TYPE_FIXED,
            'value' => 5,
            'max_uses' => 1,
            'used_count' => 0,
            'reserved_count' => 0,
            'is_active' => true,
        ]);
        $coupon->products()->sync([$product->id]);

        $order = Order::create([
            'tenant_id' => $product->tenant_id,
            'user_id' => null,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 95,
            'email' => 'buyer-p06@example.test',
            'coupon_code' => 'P06RB1',
            'metadata' => [],
        ]);
        $svc = app(CouponCheckoutService::class);
        $this->assertTrue($svc->reserveForOrder($order->fresh()));
        $this->assertSame(1, (int) $coupon->fresh()->reserved_count);

        $svc->releaseReservationFromOrder($order->fresh(), persistMetadata: false);
        $order->delete();

        $this->assertSame(0, (int) $coupon->fresh()->reserved_count);
        $this->assertGreaterThanOrEqual(0, (int) $coupon->fresh()->reserved_count);
    }

    public function test_coupon_release_is_idempotent_and_never_negative(): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $product = $this->createTestProduct(['tenant_id' => $seller->id, 'price' => 50]);
        $coupon = Coupon::create([
            'tenant_id' => $product->tenant_id,
            'code' => 'P06IDEM',
            'type' => Coupon::TYPE_FIXED,
            'value' => 5,
            'max_uses' => 5,
            'used_count' => 0,
            'reserved_count' => 0,
            'is_active' => true,
        ]);
        $coupon->products()->sync([$product->id]);
        $order = Order::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 45,
            'email' => 'idem-p06@example.test',
            'coupon_code' => 'P06IDEM',
            'metadata' => [],
        ]);
        $svc = app(CouponCheckoutService::class);
        $this->assertTrue($svc->reserveForOrder($order->fresh()));
        $svc->releaseReservationFromOrder($order->fresh());
        $svc->releaseReservationFromOrder($order->fresh());
        $this->assertSame(0, (int) $coupon->fresh()->reserved_count);
    }

    public function test_webhook_dedup_begin_release_allows_retry_after_failure(): void
    {
        $key = 'evt-p06-'.Str::uuid();
        $this->assertTrue(GatewayWebhookEventDedup::begin('xpag', $key));
        $this->assertFalse(GatewayWebhookEventDedup::begin('xpag', $key));
        GatewayWebhookEventDedup::release('xpag', $key);
        $this->assertTrue(GatewayWebhookEventDedup::begin('xpag', $key));
        GatewayWebhookEventDedup::complete('xpag', $key);
        $this->assertFalse(GatewayWebhookEventDedup::begin('xpag', $key));
        $this->assertTrue(GatewayWebhookEventDedup::isCompleted('xpag', $key));
    }

    public function test_webhook_dedup_complete_is_durable_across_cache_flush(): void
    {
        $key = 'evt-p06-durable-'.Str::uuid();
        $this->assertTrue(GatewayWebhookEventDedup::begin('bspay', $key));
        GatewayWebhookEventDedup::complete('bspay', $key);
        Cache::flush();
        $this->assertTrue(GatewayWebhookEventDedup::isCompleted('bspay', $key));
        $this->assertFalse(GatewayWebhookEventDedup::begin('bspay', $key));
    }
}
