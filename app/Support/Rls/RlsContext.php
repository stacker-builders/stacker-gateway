<?php

namespace App\Support\Rls;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Contexto RLS experimental (P3.3).
 *
 * - Desligado por padrão (config getfy.rls.experimental).
 * - Preferir {@see runAsTenant()} / {@see runAsSystem()} com SET LOCAL dentro de transação.
 * - applySession* + clearSession: para middleware HTTP; sempre limpar no terminate.
 * - GUCs NÃO são invioláveis: getfy_app pode SET app.tenant_id. RLS cobre omissão de filtro,
 *   não SQLi / runtime comprometido. Policies lab ignoram access_mode=platform para getfy_app.
 */
class RlsContext
{
    public const MODE_NONE = 'none';

    public const MODE_TENANT = 'tenant';

    public const MODE_SYSTEM = 'system';

    public const MODE_AFFILIATE = 'affiliate';

    private static int $nesting = 0;

    public static function enabled(): bool
    {
        return (bool) config('getfy.rls.experimental', false);
    }

    public static function assertSafeToEnable(): void
    {
        if (! self::enabled()) {
            return;
        }

        RlsLabGuard::assertAllowed();
    }

    /**
     * Executa $callback dentro de transação com SET LOCAL (fail-closed fora dela).
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function runAsTenant(int $tenantId, callable $callback, ?int $actorUserId = null): mixed
    {
        if (! self::enabled()) {
            return $callback();
        }

        self::assertSafeToEnable();
        if ($tenantId <= 0) {
            throw new \InvalidArgumentException('RlsContext: tenant_id inválido.');
        }

        return self::runInTransaction(function () use ($tenantId, $actorUserId, $callback) {
            self::setLocal(self::MODE_TENANT, $tenantId, $actorUserId);

            return $callback();
        });
    }

    /**
     * Worker/system: access_mode=system + tenant explícito (policies getfy_system).
     * Não usar no pool HTTP público.
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function runAsSystem(int $tenantId, callable $callback, ?int $actorUserId = null): mixed
    {
        if (! self::enabled()) {
            return $callback();
        }

        self::assertSafeToEnable();
        if ($tenantId <= 0) {
            throw new \InvalidArgumentException('RlsContext: tenant_id inválido para system.');
        }

        $connection = self::systemConnectionName();

        return self::runInTransaction(function () use ($tenantId, $actorUserId, $callback) {
            self::setLocal(self::MODE_SYSTEM, $tenantId, $actorUserId);

            return $callback();
        }, $connection);
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function runWithoutContext(callable $callback): mixed
    {
        if (! self::enabled()) {
            return $callback();
        }

        return self::runInTransaction(function () use ($callback) {
            self::setLocal(self::MODE_NONE, null, null);

            return $callback();
        });
    }

    public static function applySessionTenant(int $tenantId, ?int $actorUserId = null): void
    {
        if (! self::enabled()) {
            return;
        }
        self::assertSafeToEnable();
        if ($tenantId <= 0) {
            return;
        }
        self::setSession(self::MODE_TENANT, $tenantId, $actorUserId);
    }

    public static function clearSession(?string $connection = null): void
    {
        if (! self::enabled()) {
            return;
        }
        if (! (bool) config('getfy.rls.clear_on_terminate', true)) {
            return;
        }

        $conn = $connection ?? DB::getDefaultConnection();
        if (DB::connection($conn)->getDriverName() !== 'pgsql') {
            return;
        }

        try {
            // RESET remove GUCs custom da sessão — crítico com conexões persistentes.
            DB::connection($conn)->statement("SELECT set_config('app.access_mode', '', false)");
            DB::connection($conn)->statement("SELECT set_config('app.tenant_id', '', false)");
            DB::connection($conn)->statement("SELECT set_config('app.actor_user_id', '', false)");
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function currentAccessMode(): string
    {
        if (! self::enabled() || DB::getDriverName() !== 'pgsql') {
            return self::MODE_NONE;
        }
        try {
            $v = DB::selectOne("SELECT current_setting('app.access_mode', true) AS v");

            return ($v->v ?? '') !== '' ? (string) $v->v : self::MODE_NONE;
        } catch (Throwable) {
            return self::MODE_NONE;
        }
    }

    public static function currentTenantId(): ?int
    {
        if (! self::enabled() || DB::getDriverName() !== 'pgsql') {
            return null;
        }
        try {
            $v = DB::selectOne("SELECT NULLIF(current_setting('app.tenant_id', true), '') AS v");
            if ($v === null || $v->v === null || $v->v === '') {
                return null;
            }

            return (int) $v->v;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    private static function runInTransaction(callable $callback, ?string $connection = null): mixed
    {
        $conn = $connection ?? DB::getDefaultConnection();
        self::$nesting++;
        try {
            return DB::connection($conn)->transaction(function () use ($callback) {
                return $callback();
            });
        } finally {
            self::$nesting = max(0, self::$nesting - 1);
        }
    }

    private static function setLocal(string $mode, ?int $tenantId, ?int $actorUserId): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('SELECT set_config(?, ?, true)', ['app.access_mode', $mode]);
        DB::statement('SELECT set_config(?, ?, true)', ['app.tenant_id', $tenantId !== null ? (string) $tenantId : '']);
        DB::statement('SELECT set_config(?, ?, true)', ['app.actor_user_id', $actorUserId !== null ? (string) $actorUserId : '']);
    }

    private static function setSession(string $mode, ?int $tenantId, ?int $actorUserId): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('SELECT set_config(?, ?, false)', ['app.access_mode', $mode]);
        DB::statement('SELECT set_config(?, ?, false)', ['app.tenant_id', $tenantId !== null ? (string) $tenantId : '']);
        DB::statement('SELECT set_config(?, ?, false)', ['app.actor_user_id', $actorUserId !== null ? (string) $actorUserId : '']);
    }

    private static function systemConnectionName(): string
    {
        $name = config('getfy.rls.system_connection');

        return is_string($name) && $name !== '' ? $name : DB::getDefaultConnection();
    }
}
