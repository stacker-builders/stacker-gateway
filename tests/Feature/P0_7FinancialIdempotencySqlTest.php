<?php

namespace Tests\Feature;

use App\Models\GatewayWebhookEventReceipt;
use App\Support\GatewayWebhookEventDedup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class P0_7FinancialIdempotencySqlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! filter_var(env('P0_7_PG_CONCURRENCY', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('Defina P0_7_PG_CONCURRENCY=1 para executar os testes P0.7.');
        }

        $driver = (string) config('database.default');
        $database = (string) config("database.connections.{$driver}.database");
        if ($driver !== 'pgsql' || ! str_starts_with($database, 'stacker_p0')) {
            $this->markTestSkipped('P0.7 exige Postgres descartável stacker_p0*.');
        }

        GatewayWebhookEventReceipt::query()->delete();
        Cache::flush();

        $ref = new \ReflectionClass(GatewayWebhookEventDedup::class);
        $ref->setStaticPropertyValue('activeAttempts', []);
    }

    public function test_sql_receipt_blocks_duplicates_without_redis_or_file(): void
    {
        $scope = GatewayWebhookEventDedup::defaultScope(10, 'xpag:tenant:10');
        $key = 'cashout:evt-p07-1';

        $this->assertTrue(GatewayWebhookEventDedup::begin('xpag', $key, $scope));
        GatewayWebhookEventDedup::complete('xpag', $key, scope: $scope);

        // Redis/cache indisponível ou limpo não pode reabrir evento concluído.
        Cache::flush();
        $dir = storage_path('app/private/webhook-dedup');
        if (is_dir($dir)) {
            File::deleteDirectory($dir);
        }

        $this->assertTrue(GatewayWebhookEventDedup::isCompleted('xpag', $key, $scope));
        $this->assertFalse(GatewayWebhookEventDedup::begin('xpag', $key, $scope));
    }

    public function test_release_allows_legitimate_retry(): void
    {
        $scope = GatewayWebhookEventDedup::defaultScope(11, 'bspay:tenant:11');
        $key = 'cashout:evt-p07-release';

        $this->assertTrue(GatewayWebhookEventDedup::begin('bspay', $key, $scope));
        GatewayWebhookEventDedup::release('bspay', $key, $scope, 'falha temporaria');
        $this->assertTrue(GatewayWebhookEventDedup::begin('bspay', $key, $scope));
    }

    public function test_abandoned_processing_is_recovered_after_lease_expiration(): void
    {
        $scope = GatewayWebhookEventDedup::defaultScope(12, 'versell:tenant:12');
        $key = 'cashout:evt-p07-lease';

        $this->assertTrue(GatewayWebhookEventDedup::begin('versell', $key, $scope));

        GatewayWebhookEventReceipt::query()->update([
            'processing_until' => now()->subMinutes(5),
        ]);

        $this->assertTrue(GatewayWebhookEventDedup::begin('versell', $key, $scope));
    }

    public function test_scope_isolated_by_tenant_and_account(): void
    {
        $scopeA = GatewayWebhookEventDedup::defaultScope(21, 'xpag:tenant:21');
        $scopeB = GatewayWebhookEventDedup::defaultScope(22, 'xpag:tenant:22');
        $key = 'cashin:evt-p07-scope';

        $this->assertTrue(GatewayWebhookEventDedup::begin('xpag', $key, $scopeA));
        $this->assertTrue(GatewayWebhookEventDedup::begin('xpag', $key, $scopeB));
    }

    public function test_legacy_done_file_blocks_replay_during_transition(): void
    {
        $gateway = 'versell';
        $eventKey = 'legacy:evt-p07-transition';
        $hash = hash('sha256', $gateway.'|'.$eventKey);
        $dir = storage_path('app/private/webhook-dedup');
        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        file_put_contents($dir.DIRECTORY_SEPARATOR.$hash.'.done', (string) time());

        $scope = GatewayWebhookEventDedup::defaultScope(30, 'versell:tenant:30');
        $this->assertFalse(GatewayWebhookEventDedup::begin($gateway, $eventKey, $scope));
    }

    public function test_old_worker_cannot_complete_after_lease_steal(): void
    {
        $scope = GatewayWebhookEventDedup::defaultScope(40, 'xpag:tenant:40');
        $key = 'cashout:evt-p07-steal-complete';

        $this->assertTrue(GatewayWebhookEventDedup::begin('xpag', $key, $scope));

        // Expira lease e simula steal por outro worker (novo begin).
        GatewayWebhookEventReceipt::query()->update([
            'processing_until' => now()->subMinutes(5),
        ]);
        $this->assertTrue(GatewayWebhookEventDedup::begin('xpag', $key, $scope));
        $this->assertSame(2, (int) GatewayWebhookEventReceipt::query()->value('attempt_count'));

        // Worker antigo: attempt local obsoleto (1) enquanto o DB está em attempt 2 pós-steal.
        $ref = new \ReflectionClass(GatewayWebhookEventDedup::class);
        $map = $ref->getStaticPropertyValue('activeAttempts');
        $this->assertNotEmpty($map);
        $mapKey = array_key_last($map); // chave do begin mais recente neste teste
        $map[$mapKey] = 1;
        $ref->setStaticPropertyValue('activeAttempts', $map);
        $this->assertSame(1, $ref->getStaticPropertyValue('activeAttempts')[$mapKey]);

        GatewayWebhookEventDedup::complete('xpag', $key, scope: $scope);

        $row = GatewayWebhookEventReceipt::query()->first();
        $this->assertSame(GatewayWebhookEventReceipt::STATUS_PROCESSING, $row->status);
        $this->assertNull($row->completed_at);
        $this->assertSame(2, (int) $row->attempt_count);

        // Sem begin local (mapa vazio): complete também é recusado.
        $ref->setStaticPropertyValue('activeAttempts', []);
        GatewayWebhookEventDedup::complete('xpag', $key, scope: $scope);
        $this->assertSame(GatewayWebhookEventReceipt::STATUS_PROCESSING, GatewayWebhookEventReceipt::query()->value('status'));
    }
}
