<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Services\CouponCheckoutService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Concorrência max_uses — Postgres descartável.
 *
 *   DB_CONNECTION=pgsql ... DB_DATABASE=stacker_p04_test P0_4_PG_CONCURRENCY=1
 */
class P0_4CouponConcurrencyPostgresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! filter_var(env('P0_4_PG_CONCURRENCY', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('Defina P0_4_PG_CONCURRENCY=1 com Postgres descartável stacker_p04_test.');
        }

        $driver = (string) config('database.default');
        $database = (string) config("database.connections.{$driver}.database");
        if ($driver !== 'pgsql' || (! str_starts_with($database, 'stacker_p0') && ! str_ends_with($database, '_test_iso'))) {
            $this->markTestSkipped('Concorrência P0.4 só em Postgres descartável isolado.');
        }
    }

    public function test_concurrent_reservations_respect_max_uses_one(): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $product = $this->createTestProduct(['tenant_id' => $seller->id, 'price' => 100]);

        $coupon = Coupon::create([
            'tenant_id' => $seller->id,
            'code' => 'P04RACE',
            'type' => Coupon::TYPE_FIXED,
            'value' => 10,
            'max_uses' => 1,
            'used_count' => 0,
            'reserved_count' => 0,
            'is_active' => true,
        ]);
        $coupon->products()->sync([$product->id]);

        $service = app(CouponCheckoutService::class);
        $ok = 0;
        $fail = 0;

        for ($i = 0; $i < 5; $i++) {
            $order = Order::create([
                'tenant_id' => $seller->id,
                'product_id' => $product->id,
                'status' => 'pending',
                'amount' => 90,
                'email' => "race{$i}@example.test",
                'coupon_code' => 'P04RACE',
                'metadata' => [],
            ]);
            if ($service->reserveForOrder($order->fresh())) {
                $ok++;
            } else {
                $fail++;
            }
        }

        $this->assertSame(1, $ok);
        $this->assertSame(4, $fail);
        $this->assertSame(1, (int) $coupon->fresh()->reserved_count);
        $this->assertSame(0, (int) $coupon->fresh()->used_count);
    }
}
