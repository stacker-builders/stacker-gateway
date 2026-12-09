<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Rls\RlsContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Aplica contexto tenant após autenticação seller/team (server-side).
 * Não lê tenant_id do cliente. Limpa GUCs no terminate (conexões persistentes).
 */
class ApplyRlsTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! RlsContext::enabled()) {
            return $next($request);
        }

        $user = $request->user();
        if ($user instanceof User) {
            $tenantId = $this->resolveTenantId($user);
            if ($tenantId !== null) {
                RlsContext::applySessionTenant($tenantId, (int) $user->id);
            }
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        RlsContext::clearSession();
    }

    private function resolveTenantId(User $user): ?int
    {
        // Platform admin: sem tenant de loja — não setar modo tenant global
        if (method_exists($user, 'isPlatformAdmin') && $user->isPlatformAdmin()) {
            return null;
        }
        if ($user->tenant_id !== null && (int) $user->tenant_id > 0) {
            return (int) $user->tenant_id;
        }
        // Seller dono: tenant_id pode ser o próprio id após EnsureAdminHasTenant
        if (in_array($user->role, [User::ROLE_ADMIN, User::ROLE_INFOPRODUTOR], true)) {
            return (int) $user->id;
        }

        return null;
    }
}
