<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gera nonce CSP cedo no ciclo (antes da view) para @vite e scripts inline.
 * Em ambientes não-produção o CSP não é emitido — nonce ainda é compartilhado (no-op seguro).
 */
class AssignCspNonce
{
    public const REQUEST_ATTR = 'csp_nonce';

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = base64_encode(random_bytes(16));
        $request->attributes->set(self::REQUEST_ATTR, $nonce);
        view()->share('cspNonce', $nonce);

        try {
            Vite::useCspNonce($nonce);
        } catch (\Throwable) {
            // Vite facade pode não estar disponível em alguns contextos CLI/test.
        }

        return $next($request);
    }
}
