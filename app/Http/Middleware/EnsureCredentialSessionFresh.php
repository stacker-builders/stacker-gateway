<?php

namespace App\Http\Middleware;

use App\Services\Auth\CredentialSessionRevoker;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P1.1 / R3-13 — invalida sessões após troca de credenciais em qualquer SESSION_DRIVER.
 */
class EnsureCredentialSessionFresh
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            return $next($request);
        }

        if (! CredentialSessionRevoker::sessionMatchesUser($user, $request)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson() || $request->header('X-Inertia')) {
                return redirect()->guest(
                    $request->is('plataforma') || $request->is('plataforma/*')
                        ? url('/plataforma/login')
                        : url('/login')
                );
            }

            return redirect()->guest(
                $request->is('plataforma') || $request->is('plataforma/*')
                    ? url('/plataforma/login')
                    : url('/login')
            )->withErrors(['email' => 'Sessão encerrada. Faça login novamente.']);
        }

        return $next($request);
    }
}
