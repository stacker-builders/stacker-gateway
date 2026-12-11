<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Faixas publicadas pela Cloudflare (https://www.cloudflare.com/ips/).
 * Usadas só para decidir se CF-Connecting-IP foi escrito pelo edge, não pelo cliente.
 */
class CloudflareIpRanges
{
    /**
     * @var array<int, string>
     */
    private const IPV4 = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
    ];

    /**
     * @var array<int, string>
     */
    private const IPV6 = [
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    public static function contains(?string $ip): bool
    {
        $ip = trim((string) $ip);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return IpUtils::checkIp($ip, array_merge(self::IPV4, self::IPV6));
    }
}
