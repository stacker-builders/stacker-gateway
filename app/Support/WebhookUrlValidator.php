<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * P2.4 / R2-17 · R3-22 — validação de destinos HTTP controlados por usuário (webhooks / downloads).
 * Não cobre clientes internos confiáveis (adquirentes, Evolution, Telegram, etc.).
 */
final class WebhookUrlValidator
{
    public const MAX_URL_LENGTH = 2048;

    /** @var list<int> */
    private const ALLOWED_HTTPS_PORTS = [443];

    /** @var list<int> */
    private const ALLOWED_HTTP_PORTS = [80];

    /** @var (callable(string): list<string>)|null */
    private static $dnsResolver = null;

    /**
     * Testes: substituir resolução DNS (ex.: rebinding simulado).
     *
     * @param  (callable(string): list<string>)|null  $resolver
     */
    public static function setDnsResolver(?callable $resolver): void
    {
        self::$dnsResolver = $resolver;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertAllowed(string $url): void
    {
        self::assertAllowedAndResolve($url);
    }

    /**
     * @return array{url: string, host: string, port: int, scheme: string, ips: list<string>, pinned_ip: string}
     *
     * @throws InvalidArgumentException
     */
    public static function assertAllowedAndResolve(string $url): array
    {
        $trimmed = trim($url);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_URL_LENGTH) {
            throw new InvalidArgumentException('URL inválida.');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1 || str_contains($trimmed, '\\')) {
            throw new InvalidArgumentException('URL inválida.');
        }

        $parts = parse_url($trimmed);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new InvalidArgumentException('URL inválida.');
        }

        $scheme = strtolower((string) $parts['scheme']);
        $allowHttp = app()->environment('local');
        if ($scheme === 'https') {
            // ok
        } elseif ($scheme === 'http' && $allowHttp) {
            // ok
        } else {
            throw new InvalidArgumentException(
                $allowHttp
                    ? 'Apenas HTTPS ou HTTP (ambiente local) é permitido.'
                    : 'Apenas HTTPS é permitido para webhooks.'
            );
        }

        if (! empty($parts['user']) || ! empty($parts['pass'])) {
            throw new InvalidArgumentException('URL não pode conter usuário ou senha.');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $allowedPorts = $scheme === 'https' ? self::ALLOWED_HTTPS_PORTS : self::ALLOWED_HTTP_PORTS;
        if (! in_array($port, $allowedPorts, true)) {
            throw new InvalidArgumentException('Porta de destino não permitida.');
        }

        $host = self::normalizeHost((string) $parts['host']);
        if ($host === null) {
            throw new InvalidArgumentException('Host inválido.');
        }

        if (self::hostNameIsBlocked($host)) {
            throw new InvalidArgumentException('Destino não permitido.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (! self::isPublicIp($host)) {
                throw new InvalidArgumentException('IP de destino não permitido.');
            }

            return [
                'url' => $trimmed,
                'host' => $host,
                'port' => $port,
                'scheme' => $scheme,
                'ips' => [$host],
                'pinned_ip' => $host,
            ];
        }

        $ips = self::resolveHostToIps($host);
        if ($ips === []) {
            throw new InvalidArgumentException('Não foi possível resolver o host.');
        }

        foreach (array_unique($ips) as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new InvalidArgumentException('O host resolve para um endereço não permitido.');
            }
        }

        $unique = array_values(array_unique($ips));

        return [
            'url' => $trimmed,
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme,
            'ips' => $unique,
            'pinned_ip' => $unique[0],
        ];
    }

    private static function normalizeHost(string $host): ?string
    {
        $host = strtolower(trim($host));
        if ($host === '' || str_contains($host, ' ')) {
            return null;
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        if (function_exists('idn_to_ascii')) {
            $ascii = @idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $host = strtolower($ascii);
            }
        }

        return $host !== '' ? $host : null;
    }

    private static function hostNameIsBlocked(string $host): bool
    {
        $blocked = [
            'localhost',
            'localhost.localdomain',
            'ip6-localhost',
            'ip6-loopback',
            'metadata.google.internal',
            'metadata',
        ];
        if (in_array($host, $blocked, true)) {
            return true;
        }

        foreach (['.localhost', '.local', '.internal', '.localdomain', '.intranet', '.lan', '.home', '.corp'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        // IP decimal / octal tricks as hostname labels
        if (preg_match('/^\d+$/', $host) === 1) {
            return true;
        }

        if (! filter_var($host, FILTER_VALIDATE_IP) && preg_match('/^\d{1,3}(?:\.\d{1,3}){3}$/', $host) === 1) {
            // Invalid dotted forms that aren't valid IPs still look like literals
            return true;
        }

        return false;
    }

    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip);
        if ($ip === '') {
            return false;
        }

        // IPv4-mapped IPv6 → validar o IPv4 embutido
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $mapped = substr($ip, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return self::isPublicIp($mapped);
            }
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }

            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }

            // CGNAT 100.64.0.0/10
            if (($long & 0xFFC00000) === 0x64400000) {
                return false;
            }

            // 0.0.0.0/8
            if (($long & 0xFF000000) === 0) {
                return false;
            }

            // 169.254.0.0/16 (link-local / cloud metadata) — reforço explícito
            if (($long & 0xFFFF0000) === 0xA9FE0000) {
                return false;
            }

            return true;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }

            $bin = @inet_pton($ip);
            if ($bin === false || strlen($bin) !== 16) {
                return false;
            }

            // fe80::/10 link-local
            $b0 = ord($bin[0]);
            $b1 = ord($bin[1]);
            if ($b0 === 0xfe && ($b1 & 0xc0) === 0x80) {
                return false;
            }

            // fc00::/7 unique local
            if (($b0 & 0xfe) === 0xfc) {
                return false;
            }

            // ::1 loopback already NO_RES; explicit
            if ($ip === '::1') {
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function resolveHostToIps(string $host): array
    {
        if (self::$dnsResolver !== null) {
            $resolved = (self::$dnsResolver)($host);

            return array_values(array_filter(
                array_map('strval', is_array($resolved) ? $resolved : []),
                static fn (string $ip): bool => $ip !== ''
            ));
        }

        $ips = [];

        if (function_exists('dns_get_record')) {
            $flags = DNS_A;
            if (\defined('DNS_AAAA')) {
                $flags |= DNS_AAAA;
            }
            $records = @dns_get_record($host, $flags);
            if (is_array($records)) {
                foreach ($records as $r) {
                    if (! empty($r['ip'])) {
                        $ips[] = (string) $r['ip'];
                    }
                    if (! empty($r['ipv6'])) {
                        $ips[] = (string) $r['ipv6'];
                    }
                }
            }
        }

        if ($ips === []) {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                foreach ($resolved as $ip) {
                    if ($ip !== '') {
                        $ips[] = (string) $ip;
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }
}
