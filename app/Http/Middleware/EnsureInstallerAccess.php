<?php

namespace App\Http\Middleware;

use App\Support\InstallerGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restringe o instalador web: desabilitado após install ou via INSTALLER_ENABLED=false.
 * Lê .env diretamente para não depender de config cache (P0.5).
 */
class EnsureInstallerAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (InstallerGuard::isAppInstalled()) {
            abort(404);
        }

        if (! InstallerGuard::isInstallerEnabled()) {
            abort(404);
        }

        $expected = InstallerGuard::expectedToken();
        // Token obrigatório para mutações (cookie HttpOnly / header / body — sem query string).
        if ($expected !== '') {
            $provided = $request->cookie(InstallerGuard::COOKIE_INSTALLER)
                ?? $request->header('X-Installer-Token')
                ?? $request->input('installer_token');
            if (! is_string($provided) || ! hash_equals($expected, $provided)) {
                // Páginas estáticas do wizard: permitir carregar UI; API exige token.
                if ($request->isMethod('get') && ! $request->is('install/api.php') && ! $request->is('install/api')) {
                    return $next($request);
                }
                abort(403, 'Token de instalação inválido.');
            }
        }

        return $next($request);
    }
}
