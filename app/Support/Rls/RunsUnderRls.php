<?php

namespace App\Support\Rls;

trait RunsUnderRls
{
    protected function runUnderWithdrawalRls(int $withdrawalId, callable $fn): mixed
    {
        if (! RlsContext::enabled()) {
            return $fn();
        }

        return RlsJobRunner::withWithdrawal($withdrawalId, $fn);
    }

    protected function runUnderOrderRls(int $orderId, callable $fn): mixed
    {
        if (! RlsContext::enabled()) {
            return $fn();
        }

        return RlsJobRunner::withOrder($orderId, $fn);
    }

    protected function runUnderTenantRls(int $tenantId, callable $fn): mixed
    {
        if (! RlsContext::enabled() || $tenantId <= 0) {
            return $fn();
        }

        return RlsJobRunner::withTenant($tenantId, $fn);
    }
}
