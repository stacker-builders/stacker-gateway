<?php

namespace App\Jobs\Middleware;

use App\Support\Rls\RlsContext;
use Closure;

/**
 * Limpa GUCs após cada job (sucesso/falha). O job deve chamar runAsTenant/runAsSystem
 * para o trabalho real — este middleware não é substituto de SET LOCAL.
 */
class ApplyRlsJobContext
{
    public function handle(object $job, Closure $next): mixed
    {
        if (! RlsContext::enabled()) {
            return $next($job);
        }

        try {
            return $next($job);
        } finally {
            RlsContext::clearSession();
        }
    }
}
