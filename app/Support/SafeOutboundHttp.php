<?php

namespace App\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Cliente HTTP para URLs controladas por usuário: revalida destino, desliga redirects,
 * fixa DNS (anti-rebinding) e aplica timeouts / teto de corpo.
 */
final class SafeOutboundHttp
{
    public const DEFAULT_TIMEOUT = 15;

    public const DEFAULT_CONNECT_TIMEOUT = 5;

    public const DEFAULT_MAX_BODY_BYTES = 65536;

    /**
     * @param  array<string, string>  $headers
     *
     * @throws InvalidArgumentException
     */
    public static function post(
        string $url,
        string $body,
        array $headers = [],
        ?string $bearerToken = null,
        ?int $timeout = null,
        ?int $connectTimeout = null,
        ?int $maxBodyBytes = null,
    ): Response {
        $resolved = WebhookUrlValidator::assertAllowedAndResolve($url);
        $timeout ??= (int) config('getfy.outbound_http.timeout', self::DEFAULT_TIMEOUT);
        $connectTimeout ??= (int) config('getfy.outbound_http.connect_timeout', self::DEFAULT_CONNECT_TIMEOUT);
        $maxBodyBytes ??= (int) config('getfy.outbound_http.max_body_bytes', self::DEFAULT_MAX_BODY_BYTES);

        $curl = [
            CURLOPT_RESOLVE => [
                $resolved['host'].':'.$resolved['port'].':'.$resolved['pinned_ip'],
            ],
        ];
        if (\defined('CURLOPT_MAXFILESIZE')) {
            $curl[CURLOPT_MAXFILESIZE] = max(1024, $maxBodyBytes);
        }

        $pending = Http::timeout(max(1, $timeout))
            ->connectTimeout(max(1, $connectTimeout))
            ->withOptions([
                'allow_redirects' => false,
                'verify' => true,
                'curl' => $curl,
            ])
            ->withHeaders($headers)
            ->withBody($body, $headers['Content-Type'] ?? 'application/json');

        if (is_string($bearerToken) && $bearerToken !== '') {
            $pending = $pending->withToken($bearerToken);
        }

        return $pending->post($resolved['url']);
    }
}
