<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * P2.2 — R2-19 login rate · R2-31 pixel rate (não substitui posse/auth).
 */
class P2_2LoginPixelRateLimitTest extends TestCase
{
    public function test_login_rate_limiter_registers_ip_email_and_hourly_buckets(): void
    {
        $request = \Illuminate\Http\Request::create('/login', 'POST', [
            'email' => 'victim@example.test',
            'password' => 'wrong',
        ], server: ['REMOTE_ADDR' => '203.0.113.10']);

        $callback = RateLimiter::limiter('login');
        $this->assertNotNull($callback);
        $limits = $callback($request);
        $this->assertIsArray($limits);
        $this->assertGreaterThanOrEqual(3, count($limits));
        foreach ($limits as $limit) {
            $this->assertInstanceOf(Limit::class, $limit);
        }
    }

    public function test_seller_login_returns_429_after_ip_email_burst(): void
    {
        config([
            'getfy.auth_security.rate_limits.login_per_minute_ip_email' => 2,
            'getfy.auth_security.rate_limits.login_per_minute_ip' => 100,
            'getfy.auth_security.rate_limits.login_per_hour_email' => 100,
        ]);

        User::factory()->create([
            'email' => 'seller-rate@example.test',
            'password' => bcrypt('correct-password'),
            'role' => User::ROLE_INFOPRODUTOR,
        ]);

        $payload = [
            'email' => 'seller-rate@example.test',
            'password' => 'wrong-password',
        ];

        $this->post('/login', $payload)->assertStatus(302);
        $this->post('/login', $payload)->assertStatus(302);
        $this->post('/login', $payload)->assertStatus(429);
    }

    public function test_login_ip_spray_limit_triggers_across_emails(): void
    {
        config([
            'getfy.auth_security.rate_limits.login_per_minute_ip_email' => 100,
            'getfy.auth_security.rate_limits.login_per_minute_ip' => 3,
            'getfy.auth_security.rate_limits.login_per_hour_email' => 100,
        ]);

        for ($i = 0; $i < 3; $i++) {
            $this->post('/login', [
                'email' => "spray{$i}@example.test",
                'password' => 'x',
            ])->assertStatus(302);
        }

        $this->post('/login', [
            'email' => 'spray-final@example.test',
            'password' => 'x',
        ])->assertStatus(429);
    }

    public function test_pixel_events_returns_429_after_ip_burst_without_auth_bypass(): void
    {
        config([
            'getfy.checkout_security.rate_limits.pixel_per_minute_ip' => 3,
            'getfy.checkout_security.rate_limits.pixel_per_minute_session' => 100,
        ]);

        for ($i = 0; $i < 3; $i++) {
            $response = $this->postJson('/checkout/pixel/events', [
                'checkout_session_token' => str_repeat('a', 32),
                'order_id' => 1,
                'event_name' => 'PageView',
            ]);
            // Sem posse: 4xx — mas ainda consome throttle.
            $this->assertNotSame(429, $response->status());
        }

        $this->postJson('/checkout/pixel/events', [
            'checkout_session_token' => str_repeat('a', 32),
            'order_id' => 1,
            'event_name' => 'PageView',
        ])->assertStatus(429);
    }

    public function test_pixel_routes_use_named_checkout_pixel_throttle(): void
    {
        $ack = app('router')->getRoutes()->getByName('checkout.pixel.purchase-ack');
        $events = app('router')->getRoutes()->getByName('checkout.pixel.events');
        $this->assertContains('throttle:checkout-pixel', $ack->gatherMiddleware());
        $this->assertContains('throttle:checkout-pixel', $events->gatherMiddleware());
        $this->assertNotContains('throttle:120,1', $ack->gatherMiddleware());
    }

    public function test_webhooks_gateways_remain_on_separate_throttle(): void
    {
        $route = app('router')->getRoutes()->getByName('webhooks.bspay');
        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertNotContains('throttle:checkout-pixel', $middleware);
        $this->assertNotContains('throttle:login', $middleware);
    }

    public function test_login_limiter_defaults_are_stricter_than_pre_p22(): void
    {
        $cfg = config('getfy.auth_security.rate_limits');
        $this->assertLessThanOrEqual(5, (int) $cfg['login_per_minute_ip_email']);
        $this->assertLessThanOrEqual(20, (int) $cfg['login_per_minute_ip']);
        $this->assertArrayHasKey('login_per_hour_email', $cfg);

        $pixel = config('getfy.checkout_security.rate_limits');
        $this->assertLessThanOrEqual(30, (int) $pixel['pixel_per_minute_ip']);
        $this->assertLessThan(120, (int) $pixel['pixel_per_minute_ip']);
    }
}
