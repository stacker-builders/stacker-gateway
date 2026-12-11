<?php

namespace App\Http\Middleware;

use App\Support\CloudflareIpRanges;
use App\Support\TrustedProxyResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Separa o visitante real quando o hop visto pelo proxy é um IP da Cloudflare.
 *
 * CF-Connecting-IP só é aceito se a conexão TCP no PHP veio de um proxy
 * confiável (rede privada / loopback / lista explícita) e o peer desse proxy
 * está numa faixa da Cloudflare. Um cliente na internet não rotaciona o
 * limite enviando o header direto.
 */
class ResolveCloudflareClientIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $remoteAddr = trim((string) $request->server->get('REMOTE_ADDR', ''));
        if (! $this->tcpPeerIsTrustedHop($remoteAddr)) {
            return $next($request);
        }

        $edgeIp = $this->edgeIpSeenByProxy($request, $remoteAddr);
        if (! CloudflareIpRanges::contains($edgeIp)) {
            return $next($request);
        }

        $clientIp = trim((string) $request->headers->get('CF-Connecting-IP', ''));
        if (filter_var($clientIp, FILTER_VALIDATE_IP) === false) {
            return $next($request);
        }

        $request->headers->remove('X-Forwarded-For');
        $request->headers->remove('X-Real-IP');
        $request->headers->remove('Forwarded');
        $request->server->set('REMOTE_ADDR', $clientIp);

        return $next($request);
    }

    private function tcpPeerIsTrustedHop(string $remoteAddr): bool
    {
        if ($remoteAddr === '' || filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (CloudflareIpRanges::contains($remoteAddr)) {
            return true;
        }

        $configured = config('trusted_proxies.proxies');
        $resolved = TrustedProxyResolver::resolve(
            is_string($configured) ? $configured : null,
            (string) config('app.env', 'production')
        );

        if ($resolved === '*') {
            return IpUtils::checkIp($remoteAddr, TrustedProxyResolver::privateHops());
        }

        if (! is_array($resolved) || $resolved === []) {
            return false;
        }

        return IpUtils::checkIp($remoteAddr, $resolved);
    }

    private function edgeIpSeenByProxy(Request $request, string $remoteAddr): string
    {
        if (CloudflareIpRanges::contains($remoteAddr)) {
            return $remoteAddr;
        }

        $forwarded = $request->headers->get('X-Forwarded-For');
        if (! is_string($forwarded) || trim($forwarded) === '') {
            return $remoteAddr;
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $forwarded)), static fn (string $part): bool => $part !== ''));
        $candidate = $parts[count($parts) - 1] ?? $remoteAddr;

        return filter_var($candidate, FILTER_VALIDATE_IP) ? $candidate : $remoteAddr;
    }
}
