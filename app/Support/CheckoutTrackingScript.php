<?php

namespace App\Support;

use App\Models\CheckoutSession;

/**
 * Script público da landing externa. O domínio permitido é o desta instalação,
 * lido de APP_URL na hora de servir o arquivo. A lista de parâmetros é a mesma
 * que o checkout já grava.
 */
final class CheckoutTrackingScript
{
    public const VERSION = '1';

    public static function render(): string
    {
        $path = resource_path('checkout-tracking/checkout-tracking.js');
        $source = is_file($path) ? (string) file_get_contents($path) : '';

        $appUrl = (string) config('app.url');
        $parts = parse_url($appUrl);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $protocol = in_array($scheme, ['https', 'http'], true) ? $scheme.':' : 'https:';
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== '' && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $host = strtolower($ascii);
            }
        }
        $port = $parts['port'] ?? null;
        if (is_int($port) && $port > 0) {
            $host .= ':'.$port;
        }

        $keys = array_merge(['ref'], CheckoutSession::TRACKING_FIELD_KEYS);

        return str_replace(
            ['__STACKER_CHECKOUT_HOST__', '__STACKER_CHECKOUT_PROTOCOL__', '__STACKER_TRACKING_KEYS__'],
            [json_encode($host, JSON_UNESCAPED_SLASHES), json_encode($protocol, JSON_UNESCAPED_SLASHES), json_encode(array_values($keys))],
            $source
        );
    }
}
