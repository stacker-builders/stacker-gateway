<?php

namespace App\Support;

/**
 * Lista de proxies confiáveis para o TrustProxies do Laravel.
 *
 * O valor "*" gravado pelo entrypoint Docker não pode ser passado como ['*']:
 * o middleware só trata a string '*' e, nesse caso, confia em quem quer que
 * conecte na porta do PHP (X-Forwarded-For forjado se a origem estiver exposta).
 * ['*'] ainda é pior: o Symfony não reconhece o token e não confia em ninguém,
 * então $request->ip() vira o IP do Caddy/Traefik para todos os visitantes.
 */
class TrustedProxyResolver
{
    /**
     * @return array<int, string>|string|null
     */
    public static function resolve(?string $configured, ?string $appEnv): array|string|null
    {
        $configured = trim((string) $configured);

        if ($configured === '*' || $configured === '**') {
            return self::privateHops();
        }

        if ($configured !== '') {
            return array_values(array_filter(
                array_map('trim', explode(',', $configured)),
                static fn (string $value): bool => $value !== ''
            ));
        }

        if (($appEnv ?? 'production') === 'local') {
            return '*';
        }

        return self::privateHops();
    }

    /**
     * Loopback e redes privadas (Caddy, Traefik, bridge Docker).
     * Não inclui a internet pública.
     *
     * @return array<int, string>
     */
    public static function privateHops(): array
    {
        return [
            '127.0.0.1',
            '::1',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
            'fc00::/7',
            'fe80::/10',
        ];
    }
}
