<?php

namespace Tests;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\InteractsWithGatewayWebhooks;

abstract class TestCase extends BaseTestCase
{
    use InteractsWithGatewayWebhooks;
    use RefreshDatabase {
        refreshTestDatabase as refreshTestDatabaseUnsafe;
    }

    protected function setUp(): void
    {
        // Container Docker (homolog) injeta APP_ENV=local, DB_*=pgsql/homolog, CACHE=file, REDIS=redis.
        // phpunit.xml usa force=true, mas reforçamos aqui antes do bootstrap para suítes
        // invocadas sem -c phpunit.xml e para garantir CSRF skip (runningUnitTests).
        if ($this->shouldForcePhpunitSqlite()) {
            $this->forcePhpunitProcessEnv([
                'APP_ENV' => 'testing',
                'APP_URL' => 'https://example.test',
                'CACHE_STORE' => 'array',
                'CACHE_DRIVER' => 'array',
                'SESSION_DRIVER' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => ':memory:',
                // Redis deliberadamente inacessível — evita contadores compartilhados do homolog.
                'REDIS_HOST' => '127.0.0.1',
                'REDIS_PORT' => '6399',
                'GETFY_RLS_EXPERIMENTAL' => 'false',
            ]);
            putenv('DB_HOST');
            putenv('DB_PORT');
            putenv('DB_USERNAME');
            putenv('DB_PASSWORD');
            unset(
                $_ENV['DB_HOST'], $_SERVER['DB_HOST'],
                $_ENV['DB_PORT'], $_SERVER['DB_PORT'],
                $_ENV['DB_USERNAME'], $_SERVER['DB_USERNAME'],
                $_ENV['DB_PASSWORD'], $_SERVER['DB_PASSWORD'],
            );
        }

        parent::setUp();

        // Isolamento entre testes Feature (rate limiters / cache array).
        // Não FLUSHALL em Redis operacional — apenas store array local do processo.
        Cache::flush();
        RateLimiter::clear('__phpunit_harness_noop__');
    }

    /**
     * @param  array<string, string>  $pairs
     */
    private function forcePhpunitProcessEnv(array $pairs): void
    {
        foreach ($pairs as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    private function shouldForcePhpunitSqlite(): bool
    {
        // Flags de suíte Postgres descartável — não forçar sqlite.
        foreach ([
            'P3_3_RLS_PG', 'P3_4_RLS_PG', 'P3_5_RLS_PG',
            'P0_2_PG_CONCURRENCY', 'P0_3_PG_CONCURRENCY', 'P0_4_PG_CONCURRENCY',
            'P0_5_PG_CONCURRENCY', 'P0_6_PG_CONCURRENCY', 'P0_7_PG_CONCURRENCY',
            'P2_5_PG_CONCURRENCY',
        ] as $flag) {
            $raw = $_ENV[$flag] ?? getenv($flag);
            if (filter_var($raw, FILTER_VALIDATE_BOOLEAN)) {
                return false;
            }
        }

        // Suíte padrão: sempre sqlite :memory:, mesmo com DB_* do container Docker.
        return true;
    }

    /**
     * Nunca rodar migrate:fresh no Postgres local (ex.: getfy no Docker).
     *
     * Proteções além do nome do banco:
     * - Suíte padrão força sqlite :memory: no processo.
     * - PG só se flag explícita de lab + database descartável (sem "homolog") + padrões *_iso/_synth/_test/rls lab.
     */
    protected function refreshTestDatabase()
    {
        if ($this->shouldForcePhpunitSqlite()) {
            // Não DB::purge() em :memory: — cada purge abre outro banco vazio.
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'cache.default' => 'array',
                'session.driver' => 'array',
            ]);
            \Illuminate\Support\Facades\DB::setDefaultConnection('sqlite');
        }

        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");
        $database = (string) config("database.connections.{$connection}.database");
        $isSqliteMemory = $driver === 'sqlite' && ($database === ':memory:' || $database === '');

        // Postgres descartável isolado — nunca homolog/ops.
        // P3.5: NÃO tratar stacker_p0_homolog como descartável (prefixo stacker_p0 era amplo demais).
        $isDisposablePg = $driver === 'pgsql'
            && ! str_contains($database, 'homolog')
            && ! str_contains($database, 'prod')
            && ! str_contains($database, 'operational')
            && (
                str_ends_with($database, '_test_iso')
                || (bool) preg_match('/^stacker_p0.*_(iso|synth|test)(_|$)/', $database)
                || str_starts_with($database, 'stacker_p32_rls')
                || str_starts_with($database, 'stacker_p33_rls')
            );

        // Segunda barreira: PG descartável exige flag de lab no processo.
        if ($isDisposablePg && $this->shouldForcePhpunitSqlite()) {
            throw new \RuntimeException(
                "Testes recusados: conexão pgsql/{$database} sem flag de lab PG (P0_*_PG_CONCURRENCY / P3_*_RLS_PG)."
            );
        }

        if (! $isSqliteMemory && ! $isDisposablePg) {
            throw new \RuntimeException(
                "Testes recusados: RefreshDatabase limparia {$driver}/{$database}. Use sqlite :memory: (phpunit.xml) ou Postgres descartável *_test_iso / stacker_p0*_synth — nunca homolog."
            );
        }

        $this->refreshTestDatabaseUnsafe();
    }

    /**
     * Em SQLite (phpunit) a coluna products.id continua inteira; o boot do model usaria UUID (migração só no MySQL).
     */
    protected function createTestProduct(array $overrides = []): Product
    {
        $nextId = (int) (Product::query()->max('id') ?? 0) + 1;

        $product = new Product;
        $product->forceFill(array_merge([
            'id' => (string) $nextId,
            'tenant_id' => 1,
            'name' => 'Test product',
            'slug' => 't-'.uniqid('', true),
            'type' => Product::TYPE_LINK,
            'billing_type' => Product::BILLING_ONE_TIME,
            'price' => 10,
            'currency' => 'BRL',
            'is_active' => true,
        ], $overrides));
        $product->save();

        return $product->fresh();
    }
}
