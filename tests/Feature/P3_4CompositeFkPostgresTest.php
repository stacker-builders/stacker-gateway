<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class P3_4CompositeFkPostgresTest extends TestCase
{
    protected function refreshTestDatabase(): void
    {
        // no-op lab
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('P3_3_RLS_PG') && ! env('P3_4_RLS_PG')) {
            $this->markTestSkipped('Lab PG only');
        }
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.host' => 'host.docker.internal',
            'database.connections.pgsql.port' => '55432',
            'database.connections.pgsql.database' => 'stacker_p32_rls_lab',
            'database.connections.pgsql.username' => 'getfy_app',
            'database.connections.pgsql.password' => 'p32_app_synth_only',
            'getfy.rls.experimental' => true,
            'getfy.rls.lab_guard' => true,
            'getfy.rls.require_lab_sentinel' => true,
        ]);
        DB::purge('pgsql');
        DB::reconnect('pgsql');
        $db = (string) (DB::selectOne('select current_database() as d')->d ?? '');
        if (! str_starts_with($db, 'stacker_p32_rls')) {
            $this->markTestSkipped("lab db required, got {$db}");
        }
    }

    public function test_composite_fk_exists(): void
    {
        $n = (int) DB::selectOne(
            "SELECT count(*) AS c FROM pg_constraint WHERE conname = 'orders_tenant_product_fk'"
        )->c;
        $this->assertSame(1, $n);
    }

    public function test_affiliate_safe_has_order_snapshot_not_email(): void
    {
        DB::statement("SELECT set_config('app.actor_user_id', '201', false)");
        $row = DB::selectOne('SELECT * FROM rls_lab.affiliate_commissions_safe_for_user(201) LIMIT 1');
        $this->assertNotNull($row);
        $this->assertObjectHasProperty('order_public_reference', $row);
        $this->assertObjectNotHasProperty('email', $row);
        DB::statement("SELECT set_config('app.actor_user_id', '', false)");
    }
}
