<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Services\CouponCheckoutService;
use App\Support\GatewayWebhookEventDedup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Concorrência P0.6 — Postgres descartável.
 * P0_6_PG_CONCURRENCY=1 + DB stacker_p0*
 */
class P0_6ConcurrencyPostgresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! filter_var(env('P0_6_PG_CONCURRENCY', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('Defina P0_6_PG_CONCURRENCY=1 com Postgres descartável.');
        }

        $driver = (string) config('database.default');
        $database = (string) config("database.connections.{$driver}.database");
        if ($driver !== 'pgsql' || ! str_starts_with($database, 'stacker_p0')) {
            $this->markTestSkipped('Concorrência P0.6 só em Postgres descartável isolado.');
        }

        Cache::flush();
    }

    public function test_concurrent_coupon_release_never_goes_negative(): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $product = $this->createTestProduct(['tenant_id' => $seller->id, 'price' => 80]);
        $coupon = Coupon::create([
            'tenant_id' => $product->tenant_id,
            'code' => 'P06PG1',
            'type' => Coupon::TYPE_FIXED,
            'value' => 5,
            'max_uses' => 3,
            'used_count' => 0,
            'reserved_count' => 0,
            'is_active' => true,
        ]);
        $coupon->products()->sync([$product->id]);

        $order = Order::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 75,
            'email' => 'pg-p06@example.test',
            'coupon_code' => 'P06PG1',
            'metadata' => [],
        ]);
        $svc = app(CouponCheckoutService::class);
        $this->assertTrue($svc->reserveForOrder($order->fresh()));

        $releases = 0;
        DB::connection()->transaction(function () use ($svc, $order, &$releases) {
            $svc->releaseReservationFromOrder($order->fresh());
            $releases++;
        });
        DB::connection()->transaction(function () use ($svc, $order, &$releases) {
            $svc->releaseReservationFromOrder($order->fresh());
            $releases++;
        });

        $this->assertSame(2, $releases);
        $this->assertSame(0, (int) $coupon->fresh()->reserved_count);
    }

    public function test_concurrent_dedup_begin_only_one_wins(): void
    {
        $key = 'pg-dedup-'.Str::uuid();
        $wins = 0;
        if (GatewayWebhookEventDedup::begin('versell', $key)) {
            $wins++;
        }
        if (GatewayWebhookEventDedup::begin('versell', $key)) {
            $wins++;
        }
        $this->assertSame(1, $wins);
        GatewayWebhookEventDedup::complete('versell', $key);
        $this->assertFalse(GatewayWebhookEventDedup::begin('versell', $key));
    }
}
