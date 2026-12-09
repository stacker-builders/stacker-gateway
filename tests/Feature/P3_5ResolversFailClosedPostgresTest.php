<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class P3_5ResolversFailClosedPostgresTest extends TestCase
{
    protected function refreshTestDatabase(): void
    {
        // no-op lab
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('P3_5_RLS_PG') && ! env('P3_3_RLS_PG') && ! env('P3_4_RLS_PG')) {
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

    public function test_affiliate_safe_fails_closed_without_actor(): void
    {
        DB::statement("SELECT set_config('app.actor_user_id', '', false)");
        $n = (int) DB::selectOne('SELECT count(*)::int AS c FROM rls_lab.affiliate_commissions_safe_for_user(201)')->c;
        $this->assertSame(0, $n);
    }

    public function test_affiliate_safe_fails_closed_on_mismatch(): void
    {
        DB::statement("SELECT set_config('app.actor_user_id', '999', false)");
        $n = (int) DB::selectOne('SELECT count(*)::int AS c FROM rls_lab.affiliate_commissions_safe_for_user(201)')->c;
        $this->assertSame(0, $n);
    }

    public function test_affiliate_safe_allows_matching_actor_without_email_column(): void
    {
        DB::statement("SELECT set_config('app.actor_user_id', '201', false)");
        $row = DB::selectOne('SELECT * FROM rls_lab.affiliate_commissions_safe_for_user(201) LIMIT 1');
        $this->assertNotNull($row);
        $this->assertObjectHasProperty('order_public_reference', $row);
        $this->assertObjectNotHasProperty('email', $row);
        $this->assertObjectNotHasProperty('cpf', $row);
        DB::statement("SELECT set_config('app.actor_user_id', '', false)");
    }

    public function test_list_due_card_subscriptions_exists(): void
    {
        $n = (int) DB::selectOne(
            "SELECT count(*)::int AS c FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='rls_lab' AND p.proname='list_due_card_subscriptions'"
        )->c;
        $this->assertSame(1, $n);
    }

    public function test_composite_fks_still_present(): void
    {
        $n = (int) DB::selectOne(
            "SELECT count(*)::int AS c FROM pg_constraint WHERE conname IN ('orders_tenant_product_fk','refund_requests_tenant_order_fk')"
        )->c;
        $this->assertSame(2, $n);
    }
}
