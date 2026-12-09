<?php

namespace App\Http\Middleware;

use App\Support\DockerSetupState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureInstalled
{
    /**
     * Redirect to /install when the application has not been installed yet.
     * Lê .env diretamente para não depender do config cache (evita redirect loop pós-instalação).
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('up') || $request->is('up/*') || $request->is('install') || $request->is('install/*')
            || $request->is('docker-setup') || $request->is('docker-setup/*')
            || $request->is('criar-admin') || $request->is('criar-admin/*')
            || $request->is('manifest.json') || $request->is('painel-sw.js') || $request->is('firebase-messaging-sw.js')
            || $request->is('.well-known/*')) {
            return $next($request);
        }

        if (DockerSetupState::isDocker() && DockerSetupState::isSetupDone()) {
            return $next($request);
        }

        if (! $this->isInstalled()) {
            return redirect('/install', 302);
        }

        return $next($request);
    }

    private function isInstalled(): bool
    {
        return \App\Support\InstallerGuard::isAppInstalled();
    }
}
