<?php

namespace Tests\Feature;

use App\Support\Rls\RlsCheckout;
use App\Support\Rls\RlsContext;
use App\Support\Rls\RlsWebhook;
use App\Support\Rls\TenantOwnershipGuard;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P3.3 — integração Laravel ↔ lab RLS (getfy_app).
 * Roda só com P3_3_RLS_PG=1, contra o Postgres de laboratório.
 */
class P3_3RlsContextPostgresTest extends TestCase
{
    /** Lab RLS: nunca migrate:fresh — preserva seed sintético e policies. */
    protected function refreshTestDatabase(): void
    {
        // no-op
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('P3_3_RLS_PG')) {
            $this->markTestSkipped('Defina P3_3_RLS_PG=1 para rodar no Postgres de laboratório.');
        }

        // Força conexão do lab (hardcoded — .env do homolog não deve vazar para o piloto).
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.host' => 'host.docker.internal',
            'database.connections.pgsql.port' => '55432',
            'database.connections.pgsql.database' => 'stacker_p32_rls_lab',
            'database.connections.pgsql.username' => 'getfy_app',
            'database.connections.pgsql.password' => 'p32_app_synth_only',
            'database.connections.pgsql.search_path' => 'public',
        ]);
        DB::purge('pgsql');
        DB::setDefaultConnection('pgsql');
        DB::reconnect('pgsql');

        $driver = DB::connection('pgsql')->getDriverName();
        $database = (string) (DB::selectOne('select current_database() as d')->d ?? '');
        if ($driver !== 'pgsql' || ! str_starts_with($database, 'stacker_p32_rls')) {
            $this->markTestSkipped("Exige pgsql stacker_p32_rls* (got {$driver}/{$database}).");
        }

        config([
            'getfy.rls.experimental' => true,
            'getfy.rls.lab_guard' => true,
            'getfy.rls.require_lab_sentinel' => true,
        ]);
    }

    public function test_experimental_flag_on_and_user_is_getfy_app(): void
    {
        $this->assertTrue(RlsContext::enabled());
        $who = DB::selectOne('SELECT current_user AS u, rolbypassrls FROM pg_roles WHERE rolname = current_user');
        $this->assertSame('getfy_app', $who->u);
        $this->assertFalse((bool) $who->rolbypassrls);
    }

    public function test_fail_closed_without_context(): void
    {
        RlsContext::clearSession();
        $n = (int) DB::table('products')->count();
        $this->assertSame(0, $n);
    }

    public function test_run_as_tenant_isolates(): void
    {
        $a = RlsContext::runAsTenant(101, fn () => (int) DB::table('products')->count());
        $b = RlsContext::runAsTenant(102, fn () => (int) DB::table('products')->count());
        $this->assertSame(1, $a);
        $this->assertSame(1, $b);

        $leak = RlsContext::runAsTenant(101, function () {
            return (int) DB::table('products')->where('tenant_id', 102)->count();
        });
        $this->assertSame(0, $leak);

        // Após transação, fail-closed
        $this->assertSame(0, (int) DB::table('products')->count());
    }

    public function test_guc_platform_does_not_bypass_for_app(): void
    {
        DB::statement("SELECT set_config('app.access_mode', 'platform', false)");
        DB::statement("SELECT set_config('app.tenant_id', '101', false)");
        $this->assertSame(0, (int) DB::table('products')->count());
        RlsContext::clearSession();
    }

    public function test_checkout_resolve_slug(): void
    {
        $r = RlsCheckout::resolveProductByCheckoutSlug('checkout-a');
        $this->assertNotNull($r);
        $this->assertSame(101, $r['tenant_id']);
    }

    public function test_webhook_resolve_does_not_expose_secrets(): void
    {
        $r = RlsWebhook::resolveCredentialTenant('cajupay', 1);
        $this->assertNotNull($r);
        $this->assertSame(101, $r['tenant_id']);
        $this->assertArrayNotHasKey('credentials', $r);
    }

    public function test_cross_tenant_product_guard(): void
    {
        try {
            RlsContext::runAsTenant(101, function () {
                TenantOwnershipGuard::assertProductBelongsToTenant(
                    'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbb2',
                    101,
                    'test'
                );
            });
            $this->fail('Expected InvalidArgumentException for cross-tenant product');
        } catch (\InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression('/outro tenant|inacessível/i', $e->getMessage());
        }
    }

    public function test_rls_off_passthrough(): void
    {
        config(['getfy.rls.experimental' => false]);
        $this->assertFalse(RlsContext::enabled());
        $out = RlsContext::runAsTenant(101, fn () => 'ok');
        $this->assertSame('ok', $out);
    }

    public function test_lab_guard_rejects_wrong_database_name_logic(): void
    {
        config([
            'getfy.rls.experimental' => true,
            'getfy.rls.lab_guard' => true,
            'getfy.rls.allowed_database_prefixes' => ['never_match_prefix'],
        ]);
        $this->expectException(\RuntimeException::class);
        RlsContext::assertSafeToEnable();
    }
}
