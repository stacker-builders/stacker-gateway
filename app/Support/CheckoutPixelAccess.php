<?php

namespace App\Support;

use App\Models\CheckoutSession;
use App\Models\Order;

/**
 * Autorização de tracking/pixel: CST não pode anexar pedido alheio (NEW-12).
 */
final class CheckoutPixelAccess
{
    public static function sessionOwnsOrder(CheckoutSession $session, Order $order): bool
    {
        if ((string) $session->product_id !== (string) $order->product_id) {
            return false;
        }

        if ($session->tenant_id !== null && (int) $session->tenant_id !== (int) $order->tenant_id) {
            return false;
        }

        if ($session->order_id !== null) {
            return (int) $session->order_id === (int) $order->id;
        }

        // Sessão ainda unbound: só aceita se o pedido foi criado com este CST.
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $token = $meta['checkout_session_token'] ?? null;
        if (! is_string($token) || $token === '') {
            return false;
        }

        return hash_equals($token, (string) $session->session_token);
    }

    /**
     * Vincula session.order_id somente após posse comprovada.
     */
    public static function bindSessionToOrderIfOwned(CheckoutSession $session, Order $order): bool
    {
        if (! self::sessionOwnsOrder($session, $order)) {
            return false;
        }

        if ($session->order_id === null) {
            $session->update(['order_id' => $order->id]);
        }

        return true;
    }
}
