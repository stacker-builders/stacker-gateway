<?php

namespace App\Support;

use Illuminate\Http\Request;

class CheckoutEmbed
{
    public static function isEnabled(): bool
    {
        return (bool) config('getfy.checkout_embed.enabled', true);
    }

    public static function isEmbeddableRequest(Request $request): bool
    {
        if (! self::isEnabled()) {
            return false;
        }

        // Thank-you pages carry order-bound private data — never allow framing.
        if ($request->is('checkout/obrigado') || $request->is('api-checkout/obrigado')) {
            return false;
        }

        return $request->is('c/*')
            || $request->is('checkout/*')
            || $request->is('api-checkout')
            || $request->is('api-checkout/*')
            || $request->is('api/checkout/track');
    }
}
