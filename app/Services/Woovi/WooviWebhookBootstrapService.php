<?php

namespace App\Services\Woovi;

use App\Support\GatewayWebhookUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Cria na Woovi um webhook por evento, todos na mesma URL e com a mesma authorization.
 */
class WooviWebhookBootstrapService
{
    /** @var list<string> */
    public const EVENTS = [
        'OPENPIX:CHARGE_COMPLETED',
        'OPENPIX:DISPUTE_CREATED',
        'OPENPIX:DISPUTE_ACCEPTED',
        'OPENPIX:DISPUTE_REJECTED',
        'OPENPIX:DISPUTE_CANCELED',
        'PIX_TRANSACTION_REFUND_SENT_CONFIRMED',
        'PIX_TRANSACTION_REFUND_SENT_REJECTED',
    ];

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{credentials: array<string, mixed>, warning: ?string, created: int}
     */
    public function bootstrap(array $credentials): array
    {
        $appId = trim((string) ($credentials['app_id'] ?? $credentials['authorization'] ?? ''));
        if ($appId === '') {
            return [
                'credentials' => $credentials,
                'warning' => 'Woovi: informe o AppID para registrar os webhooks.',
                'created' => 0,
            ];
        }

        $url = GatewayWebhookUrl::forGateway('woovi');
        if ($url === '' || str_contains($url, 'localhost') || ! str_starts_with($url, 'https://')) {
            return [
                'credentials' => $credentials,
                'warning' => 'Woovi: configure GETFY_WEBHOOK_PUBLIC_URL (HTTPS público) para registrar os webhooks automaticamente.',
                'created' => 0,
            ];
        }

        try {
            $existing = $this->listForUrl($credentials, $url);
        } catch (\Throwable $e) {
            Log::warning('WooviWebhookBootstrap: listagem falhou', ['error' => $e->getMessage()]);

            return [
                'credentials' => $credentials,
                'warning' => 'Woovi: não foi possível listar webhooks ('.$e->getMessage().').',
                'created' => 0,
            ];
        }

        $secret = trim((string) ($credentials['webhook_secret'] ?? ''));
        if ($secret === '') {
            $secret = $this->authorizationFrom($existing);
        }
        if ($secret === '') {
            $secret = Str::random(40);
        }
        $credentials['webhook_secret'] = $secret;

        $registered = [];
        foreach ($existing as $webhook) {
            $event = strtoupper(trim((string) ($webhook['event'] ?? '')));
            if ($event !== '') {
                $registered[$event] = trim((string) ($webhook['authorization'] ?? ''));
            }
        }

        $created = 0;
        $failed = [];
        $mismatched = [];
        foreach (self::EVENTS as $event) {
            if (isset($registered[$event])) {
                if ($registered[$event] !== '' && ! hash_equals($secret, $registered[$event])) {
                    $mismatched[] = $event;
                }

                continue;
            }

            try {
                $this->create($credentials, $url, $event, $secret);
                $created++;
            } catch (\Throwable $e) {
                Log::warning('WooviWebhookBootstrap: criação falhou', [
                    'event' => $event,
                    'error' => $e->getMessage(),
                ]);
                $failed[] = $event;
            }
        }

        $warnings = [];
        if ($failed !== []) {
            $warnings[] = 'Woovi: não registrou '.implode(', ', $failed).'.';
        }
        if ($mismatched !== []) {
            $warnings[] = 'Woovi: estes eventos já existiam com outra authorization e continuam com a senha antiga: '.implode(', ', $mismatched).'. Apague-os no painel e teste a conexão de novo para recriar com a mesma senha.';
        }

        return [
            'credentials' => $credentials,
            'warning' => $warnings === [] ? null : implode(' ', $warnings),
            'created' => $created,
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return list<array<string, mixed>>
     */
    private function listForUrl(array $credentials, string $url): array
    {
        $response = Http::timeout(25)
            ->connectTimeout(10)
            ->withHeaders($this->headers($credentials))
            ->get($this->baseUrl($credentials).'/api/v1/webhook', ['url' => $url]);

        if (! $response->successful()) {
            throw new \RuntimeException($this->errorMessage($response->json(), $response->status()));
        }

        $body = $response->json();
        $webhooks = is_array($body) ? ($body['webhooks'] ?? []) : [];
        if (! is_array($webhooks)) {
            return [];
        }

        $target = $this->normalizeUrl($url);
        $matched = [];
        foreach ($webhooks as $webhook) {
            if (! is_array($webhook)) {
                continue;
            }
            if ($this->normalizeUrl((string) ($webhook['url'] ?? '')) !== $target) {
                continue;
            }
            $matched[] = $webhook;
        }

        return $matched;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function create(array $credentials, string $url, string $event, string $secret): void
    {
        $response = Http::timeout(25)
            ->connectTimeout(10)
            ->withHeaders($this->headers($credentials))
            ->post($this->baseUrl($credentials).'/api/v1/webhook', [
                'webhook' => [
                    'name' => 'Stacker '.$event,
                    'event' => $event,
                    'url' => $url,
                    'authorization' => $secret,
                    'isActive' => true,
                ],
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException($this->errorMessage($response->json(), $response->status()));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $webhooks
     */
    private function authorizationFrom(array $webhooks): string
    {
        foreach ($webhooks as $webhook) {
            $authorization = trim((string) ($webhook['authorization'] ?? ''));
            if ($authorization !== '') {
                return $authorization;
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, string>
     */
    private function headers(array $credentials): array
    {
        $appId = trim((string) ($credentials['app_id'] ?? $credentials['authorization'] ?? ''));

        return [
            'Authorization' => $appId,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function baseUrl(array $credentials): string
    {
        $sandbox = $credentials['sandbox'] ?? false;
        $isSandbox = $sandbox === true || $sandbox === 1 || $sandbox === '1' || $sandbox === 'true';

        return $isSandbox ? 'https://api.woovi-sandbox.com' : 'https://api.woovi.com';
    }

    private function normalizeUrl(string $url): string
    {
        return rtrim(trim($url), '/');
    }

    private function errorMessage(mixed $body, int $status): string
    {
        if (is_array($body)) {
            $error = $body['error'] ?? $body['message'] ?? null;
            if (is_string($error) && trim($error) !== '') {
                return trim($error);
            }
        }

        return 'HTTP '.$status;
    }
}
