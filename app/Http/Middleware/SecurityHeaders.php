<?php

namespace App\Http\Middleware;

use App\Support\CheckoutEmbed;
use App\Support\CheckoutThankYouAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2.1 — CSP progressivo (nonce + remoção de unsafe-eval), disclosure e HSTS.
 *
 * IDs: R2-32 / R3-19 (CSP), R3-29 / R3-08 (X-Powered-By / fingerprint app).
 * Perfis: auth (estrito) vs app/checkout (allowlist de adquirentes/pixels).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if (! CheckoutEmbed::isEmbeddableRequest($request)) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-XSS-Protection', '1; mode=block');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        // R3-29 / R3-08: não vazar runtime PHP no header HTTP.
        $response->headers->remove('X-Powered-By');
        $response->headers->remove('Server');

        if ($request->is('checkout/obrigado') || $request->is('api-checkout/obrigado')) {
            foreach (CheckoutThankYouAccess::noStoreHeaders() as $header => $value) {
                $response->headers->set($header, $value);
            }
        }

        // CSP só em produção — no local o Vite usa localhost:5173 e seria bloqueado.
        if (config('app.env') === 'production') {
            $nonce = (string) $request->attributes->get(AssignCspNonce::REQUEST_ATTR, '');
            $cspParts = $this->isAuthSurface($request)
                ? $this->authCspParts($nonce)
                : $this->appCspParts($nonce);

            if (CheckoutEmbed::isEmbeddableRequest($request)) {
                $cspParts[] = 'frame-ancestors *';
            }

            $response->headers->set('Content-Security-Policy', implode('; ', $cspParts));
        }

        if (config('app.env') === 'production' && $request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }

        return $response;
    }

    private function isAuthSurface(Request $request): bool
    {
        return $request->is(
            'login',
            'login/*',
            'cadastro',
            'cadastro/*',
            'criar-admin',
            'esqueci-senha',
            'redefinir-senha',
            'redefinir-senha/*',
            'plataforma/login',
            'plataforma/login/*',
            'm/*/login',
            'm/*/login/*',
            'm/*/esqueci-senha',
            'm/*/esqueci-senha/*',
        );
    }

    /**
     * @return list<string>
     */
    private function authCspParts(string $nonce): array
    {
        $script = $this->scriptSrcDirective($nonce, [
            'https://challenges.cloudflare.com',
            'https://*.challenges.cloudflare.com',
            'https://static.cloudflareinsights.com',
        ], includeUnsafeEval: false);

        return [
            "default-src 'self'",
            $script,
            "script-src-elem ".$this->scriptSrcElemValue($nonce, [
                'https://challenges.cloudflare.com',
                'https://*.challenges.cloudflare.com',
                'https://static.cloudflareinsights.com',
            ]),
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
            "img-src 'self' data: https: blob:",
            "font-src 'self' https://fonts.gstatic.com https://fonts.googleapis.com",
            "connect-src 'self' https://challenges.cloudflare.com https://*.challenges.cloudflare.com",
            "frame-src 'self' https://challenges.cloudflare.com https://*.challenges.cloudflare.com",
            "worker-src 'self' blob:",
            "media-src 'self' blob:",
            "base-uri 'self'",
            "object-src 'none'",
            "form-action 'self'",
        ];
    }

    /**
     * @return list<string>
     */
    private function appCspParts(string $nonce): array
    {
        $scriptHosts = [
            'https://js.stripe.com',
            'https://sdk.mercadopago.com',
            'https://http2.mlstatic.com',
            'https://*.mlstatic.com',
            'https://static.cloudflareinsights.com',
            'https://challenges.cloudflare.com',
            'https://*.challenges.cloudflare.com',
            'https://checkout.pagar.me',
            'https://connect.facebook.net',
            'https://www.googletagmanager.com',
            'https://analytics.tiktok.com',
            'https://cdn.cajupay.com.br',
            'https://*.cajupay.com.br',
            'https://pkgs.rinne.com.br',
            'https://*.rinne.com.br',
            'https://js.evervault.com',
            'https://*.evervault.com',
            'https://pay.google.com',
            'https://www.gstatic.com',
            'https://www.youtube.com',
            'https://youtube.com',
            'https://s.ytimg.com',
            'https://*.pagador.com.br',
            'https://www.paypal.com',
            'https://www.sandbox.paypal.com',
            'https://*.paypal.com',
            'https://*.paypalobjects.com',
            'https://fast.wistia.com',
            'https://fast.wistia.net',
            'https://*.wistia.com',
            'https://*.wistia.net',
        ];

        return [
            "default-src 'self'",
            // Sem unsafe-eval (R2-32/R3-19). Nonce cobre @vite + inlines; hosts cobrem SDKs.
            $this->scriptSrcDirective($nonce, $scriptHosts, includeUnsafeEval: false),
            'script-src-elem '.$this->scriptSrcElemValue($nonce, $scriptHosts),
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.cajupay.com.br https://*.cajupay.com.br https://api.cajupay.com.br https://pay.google.com https://www.gstatic.com",
            "img-src 'self' data: https: blob:",
            "font-src 'self' https://fonts.gstatic.com https://fonts.googleapis.com https://cdn.cajupay.com.br https://*.cajupay.com.br",
            "connect-src 'self' https://api.stripe.com https://api.mercadopago.com https://*.mercadopago.com https://*.mercadopago.com.br https://http2.mlstatic.com https://*.mlstatic.com https://api.mercadolibre.com https://www.mercadolibre.com https://*.mercadolibre.com https://viacep.com.br https://api.pagar.me https://connect.facebook.net https://www.facebook.com https://facebook.com https://graph.facebook.com https://*.facebook.com https://*.facebook.net https://*.a.run.app https://*.run.app https://*.on.aws https://www.googletagmanager.com https://www.google-analytics.com https://*.google-analytics.com https://analytics.google.com https://*.analytics.google.com https://stats.g.doubleclick.net https://analytics.tiktok.com https://api.cajupay.com.br https://*.cajupay.com.br https://pkgs.rinne.com.br https://api.rinne.com.br https://*.rinne.com.br https://js.evervault.com https://keys.evervault.com https://api.evervault.com https://*.evervault.com https://pay.google.com https://google.com https://www.google.com https://www.gstatic.com https://apple.com https://*.apple.com https://appleid.cdn-apple.com https://challenges.cloudflare.com https://*.challenges.cloudflare.com https://*.pagador.com.br https://*.cieloecommerce.cielo.com.br https://www.paypal.com https://www.sandbox.paypal.com https://*.paypal.com https://*.paypalobjects.com https://api.frankfurter.dev https://vimeo.com https://*.vimeo.com https://*.vimeocdn.com https://fast.wistia.com https://fast.wistia.net https://*.wistia.com https://*.wistia.net https://*.wistia.cloud wss:",
            "frame-src 'self' https://js.stripe.com https://www.mercadopago.com https://*.mercadopago.com https://*.mercadopago.com.br https://www.mercadolibre.com https://*.mercadolibre.com https://www.youtube-nocookie.com https://youtube-nocookie.com https://www.youtube.com https://youtube.com https://api.cajupay.com.br https://cdn.cajupay.com.br https://*.cajupay.com.br https://pkgs.rinne.com.br https://*.rinne.com.br https://js.evervault.com https://ui-components.evervault.com https://*.evervault.com https://pay.google.com https://*.apple.com https://challenges.cloudflare.com https://*.challenges.cloudflare.com https://www.facebook.com https://*.facebook.com https://www.paypal.com https://www.sandbox.paypal.com https://*.paypal.com https://player.vimeo.com https://vimeo.com https://*.vimeo.com https://fast.wistia.net https://fast.wistia.com https://*.wistia.net https://*.wistia.com https://www.loom.com https://loom.com https://*.loom.com https://player.mediadelivery.net https://iframe.mediadelivery.net https://*.mediadelivery.net https://player.pandavideo.com.br https://*.pandavideo.com.br https://*.tv.pandavideo.com.br",
            "worker-src 'self' blob:",
            "media-src 'self' https: blob:",
            "base-uri 'self'",
            "object-src 'none'",
            "form-action 'self'",
        ];
    }

    /**
     * @param  list<string>  $hosts
     */
    private function scriptSrcDirective(string $nonce, array $hosts, bool $includeUnsafeEval): string
    {
        $parts = ["'self'"];
        if ($nonce !== '') {
            $parts[] = "'nonce-{$nonce}'";
        }
        // Fallback legado: com nonce presente, browsers CSP2+ ignoram unsafe-inline.
        $parts[] = "'unsafe-inline'";
        if ($includeUnsafeEval) {
            $parts[] = "'unsafe-eval'";
        }
        foreach ($hosts as $host) {
            $parts[] = $host;
        }

        return 'script-src '.implode(' ', $parts);
    }

    /**
     * @param  list<string>  $hosts
     */
    private function scriptSrcElemValue(string $nonce, array $hosts): string
    {
        $parts = ["'self'"];
        if ($nonce !== '') {
            $parts[] = "'nonce-{$nonce}'";
        }
        $parts[] = "'unsafe-inline'";
        foreach ($hosts as $host) {
            $parts[] = $host;
        }

        return implode(' ', $parts);
    }
}
