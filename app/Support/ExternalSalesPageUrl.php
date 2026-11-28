<?php

namespace App\Support;

/**
 * Valida a URL da página de vendas externa sem acessá-la.
 * Só HTTPS público: sem credenciais, localhost ou endereços privados/reservados.
 */
final class ExternalSalesPageUrl
{
    public static function isAllowed(?string $url): bool
    {
        return self::rejectionReason($url) === null;
    }

    public static function rejectionReason(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || strlen($url) > 2048) {
            return 'Informe uma URL HTTPS pública, com no máximo 2048 caracteres.';
        }

        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1 || str_contains($url, '\\')) {
            return 'A URL da página de vendas é inválida.';
        }

        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return 'A URL da página de vendas é inválida.';
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            return 'Use uma URL que comece com https://.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'A URL não pode conter usuário ou senha.';
        }

        $port = $parts['port'] ?? null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return 'A URL da página de vendas é inválida.';
        }

        $host = self::normalizeHost((string) $parts['host']);
        if ($host === null || self::hostIsBlocked($host)) {
            return 'Endereços locais, privados ou reservados não são permitidos.';
        }

        return null;
    }

    private static function normalizeHost(string $host): ?string
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B."));
        if ($host === '' || str_contains($host, ' ')) {
            return null;
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $host = strtolower($ascii);
            }
        }

        return $host;
    }

    private static function hostIsBlocked(string $host): bool
    {
        $blocked = [
            'localhost',
            'localhost.localdomain',
            'ip6-localhost',
            'ip6-loopback',
        ];
        if (in_array($host, $blocked, true)) {
            return true;
        }

        foreach (['.localhost', '.local', '.internal', '.localdomain', '.intranet', '.lan', '.home', '.corp'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::ipIsBlocked($host);
        }

        if (preg_match('/^\d+$/', $host) === 1) {
            return true;
        }

        if (preg_match('/^\d{1,3}(?:\.\d{1,3}){3}$/', $host) === 1) {
            return true;
        }

        return preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) !== 1;
    }

    private static function ipIsBlocked(string $ip): bool
    {
        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($public === false) {
            return true;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long !== false && ($long & 0xFFC00000) === 0x64400000) {
                return true;
            }
        }

        return false;
    }
}
