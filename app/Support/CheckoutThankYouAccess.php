<?php

namespace App\Support;

use App\Models\ApiCheckoutSession;
use App\Models\CheckoutSession;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Possession proof for public thank-you pages.
 *
 * order_id alone must never authorize private order data. Valid proofs:
 * - temporary signed URL (relative signature → host-agnostic for white-label domains)
 * - checkout_session_token bound to the same order/product/tenant (TTL configurável)
 * - api checkout session token bound to the same API order/application/tenant
 *
 * P1.5 / R2-01 residual: URLs assinadas não embutem CST (reduz vazamento em logs/referrers);
 * CST puro expira após thank_you_cst_max_age_hours.
 */
class CheckoutThankYouAccess
{
    public static function sessionTokenForOrder(Order $order): ?string
    {
        $token = CheckoutSession::query()
            ->where('order_id', $order->id)
            ->orderByDesc('id')
            ->value('session_token');

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Params da rota thank-you. CST NÃO entra na URL assinada — a assinatura é posse suficiente.
     * Clientes que precisam do CST (pixel / upsell) recebem-no via props Inertia após autorização.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function webRouteParams(Order $order, array $extra = []): array
    {
        return array_merge(['order_id' => $order->id], $extra);
    }

    /**
     * Absolute URL for redirects/JSON clients; signature is relative (WL-safe).
     *
     * @param  array<string, mixed>  $extra
     */
    public static function webUrl(Order $order, array $extra = [], ?\DateTimeInterface $expiresAt = null): string
    {
        $relative = URL::temporarySignedRoute(
            'checkout.thank-you',
            $expiresAt ?? now()->addHours(48),
            self::webRouteParams($order, $extra),
            absolute: false
        );

        return url($relative);
    }

    /**
     * @return array<string, mixed>
     */
    public static function apiRouteParams(Order $order): array
    {
        // Assinatura relativa é posse; não embutir token da sessão API na query assinada.
        return ['order_id' => $order->id];
    }

    public static function apiUrl(Order $order, ?\DateTimeInterface $expiresAt = null): string
    {
        $relative = URL::temporarySignedRoute(
            'api-checkout.thank-you',
            $expiresAt ?? now()->addHours(48),
            self::apiRouteParams($order),
            absolute: false
        );

        return url($relative);
    }

    public static function authorizeWeb(Request $request, Order $order): bool
    {
        if ((int) $request->query('order_id', 0) !== (int) $order->id) {
            return false;
        }

        // Relative signature ignores host → compatible with custom WL domains.
        if ($request->hasValidSignature(absolute: false)) {
            return true;
        }

        $token = trim((string) $request->query('checkout_session_token', ''));
        if ($token === '') {
            $token = trim((string) $request->input('checkout_session_token', ''));
        }
        if ($token === '' || strlen($token) < 16) {
            return false;
        }

        $session = CheckoutSession::query()
            ->where('session_token', $token)
            ->first();

        if (! $session || $session->order_id === null) {
            return false;
        }

        if (! hash_equals((string) $session->session_token, $token)) {
            return false;
        }

        if ((int) $session->order_id !== (int) $order->id) {
            return false;
        }

        if ((string) $session->product_id !== (string) $order->product_id) {
            return false;
        }

        if (! self::tenantMatches($session->tenant_id, $order->tenant_id)) {
            return false;
        }

        if (! self::sessionWithinThankYouTtl($session->created_at)) {
            return false;
        }

        return true;
    }

    public static function authorizeApi(Request $request, Order $order): bool
    {
        if ((int) $request->query('order_id', 0) !== (int) $order->id) {
            return false;
        }

        if ($request->hasValidSignature(absolute: false)) {
            return true;
        }

        $token = trim((string) $request->query('token', ''));
        if ($token === '' || strlen($token) < 16 || ! $order->api_checkout_session_id) {
            return false;
        }

        $session = ApiCheckoutSession::query()->whereKey($order->api_checkout_session_id)->first();
        if (! $session || ! hash_equals((string) $session->session_token, $token)) {
            return false;
        }

        if ($session->order_id !== null && (int) $session->order_id !== (int) $order->id) {
            return false;
        }

        if ((int) $session->api_application_id !== (int) $order->api_application_id) {
            return false;
        }

        if (! self::tenantMatches($session->tenant_id, $order->tenant_id)) {
            return false;
        }

        if ($session->expires_at !== null && $session->expires_at->isPast()) {
            return false;
        }

        return true;
    }

    /**
     * Order with tenant requires an exact session tenant match (null session tenant is not enough).
     */
    private static function tenantMatches(mixed $sessionTenantId, mixed $orderTenantId): bool
    {
        if ($orderTenantId === null) {
            return true;
        }

        if ($sessionTenantId === null) {
            return false;
        }

        return (int) $sessionTenantId === (int) $orderTenantId;
    }

    /**
     * CST puro: janela desde created_at da sessão (default 48h). 0 = sem TTL (não recomendado).
     */
    private static function sessionWithinThankYouTtl(mixed $createdAt): bool
    {
        $maxAgeHours = (int) config('getfy.checkout_security.thank_you_cst_max_age_hours', 48);
        if ($maxAgeHours <= 0) {
            return true;
        }

        if ($createdAt === null) {
            return false;
        }

        try {
            $created = \Illuminate\Support\Carbon::parse($createdAt);
        } catch (\Throwable) {
            return false;
        }

        return $created->greaterThanOrEqualTo(now()->subHours($maxAgeHours));
    }

    /**
     * @return array<string, string>
     */
    public static function noStoreHeaders(): array
    {
        return [
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];
    }
}
