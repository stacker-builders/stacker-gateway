<?php

namespace App\Support\Rls;

use Illuminate\Support\Facades\DB;

/**
 * Contextualização individual de jobs (P3.4) — não substitui autorização de negócio.
 */
class RlsJobRunner
{
    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withTenant(int $tenantId, callable $callback, ?int $actorUserId = null): mixed
    {
        return RlsContext::runAsTenant($tenantId, $callback, $actorUserId);
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T|null
     */
    public static function withWithdrawal(int $withdrawalId, callable $callback): mixed
    {
        if (! RlsContext::enabled()) {
            return $callback();
        }

        $tenantId = self::resolveTenantFromDefiner(
            'SELECT tenant_id FROM rls_lab.resolve_withdrawal(?)',
            [$withdrawalId]
        );
        if ($tenantId === null) {
            return null;
        }

        return RlsContext::runAsTenant($tenantId, $callback);
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T|null
     */
    public static function withOrder(int $orderId, callable $callback): mixed
    {
        if (! RlsContext::enabled()) {
            return $callback();
        }

        $tenantId = self::resolveTenantFromDefiner(
            'SELECT tenant_id FROM rls_lab.resolve_order(?)',
            [$orderId]
        );
        if ($tenantId === null) {
            return null;
        }

        return RlsContext::runAsTenant($tenantId, $callback);
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private static function resolveTenantFromDefiner(string $sql, array $bindings): ?int
    {
        try {
            $row = DB::selectOne($sql, $bindings);
            $tid = $row->tenant_id ?? null;

            return $tid !== null && (int) $tid > 0 ? (int) $tid : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
