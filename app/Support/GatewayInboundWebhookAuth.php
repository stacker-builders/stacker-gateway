<?php

namespace App\Support;

use App\Models\GatewayCredential;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Verificação de webhooks inbound de gateways (fail-closed sem prova de origem).
 */
final class GatewayInboundWebhookAuth
{
    /**
     * HMAC SHA-256 no corpo (header sha256=... ou valor bruto).
     */
    public static function verifyHmacSha256Body(Request $request, string $gatewaySlug, ?int $tenantId, string ...$headerNames): bool
    {
        $secret = self::webhookSecret($gatewaySlug, $tenantId);
        if ($secret === null) {
            Log::warning('GatewayInboundWebhookAuth: webhook_secret não configurado', [
                'gateway' => $gatewaySlug,
                'tenant_id' => $tenantId,
            ]);

            return false;
        }

        $signature = null;
        foreach ($headerNames as $name) {
            $v = $request->header($name);
            if (is_string($v) && $v !== '') {
                $signature = $v;
                break;
            }
        }
        if ($signature === null) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        $alt = hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $signature) || hash_equals($alt, $signature);
    }

    /**
     * Asaas: authToken configurado no webhook, enviado no header asaas-access-token.
     */
    public static function verifyAsaas(Request $request, ?int $tenantId): bool
    {
        $secret = self::webhookSecret('asaas', $tenantId);
        if ($secret === null) {
            Log::warning('GatewayInboundWebhookAuth: webhook_secret não configurado', [
                'gateway' => 'asaas',
                'tenant_id' => $tenantId,
            ]);

            return false;
        }

        $token = $request->header('asaas-access-token') ?? $request->header('Asaas-Access-Token');
        if (! is_string($token) || $token === '') {
            return false;
        }

        return hash_equals($secret, $token);
    }

    /**
     * OpenPix/Woovi: Authorization header com valor igual ao webhook_secret ou HMAC.
     */
    public static function verifyWoovi(Request $request, ?int $tenantId): bool
    {
        $secret = self::webhookSecret('woovi', $tenantId);
        if ($secret === null) {
            Log::warning('GatewayInboundWebhookAuth: woovi webhook_secret não configurado', [
                'tenant_id' => $tenantId,
            ]);

            return false;
        }

        $auth = $request->header('Authorization');
        if (is_string($auth) && $auth !== '') {
            $token = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : $auth;
            if (hash_equals($secret, trim($token))) {
                return true;
            }
        }

        $signature = $request->header('X-OpenPix-Signature') ?? $request->header('X-Webhook-Signature');
        if (is_string($signature) && $signature !== '') {
            $expected = hash_hmac('sha256', $request->getContent(), $secret);

            return hash_equals($expected, $signature) || hash_equals($secret, $signature);
        }

        return false;
    }

    /**
     * BSPay (docs oficiais): allowlist de IP de origem.
     * HMAC legado só é exigido quando webhook_secret estiver configurado.
     *
     * @see https://doc.bspay.co/webhooks
     */
    public static function verifyBspay(Request $request, ?int $tenantId): bool
    {
        if (! self::verifyBspaySourceIp($request)) {
            Log::warning('GatewayInboundWebhookAuth: BSPay IP de origem rejeitado', [
                'ip' => $request->ip(),
                'tenant_id' => $tenantId,
            ]);

            return false;
        }

        $secret = self::webhookSecret('bspay', $tenantId);
        $signature = $request->header('X-Webhook-Signature') ?: $request->header('X-BSPay-Signature');
        $hasSignature = is_string($signature) && $signature !== '';

        // Sem secret legado: IP allowlist é o mecanismo oficial.
        if ($secret === null) {
            return true;
        }

        // Secret configurado ⇒ assinatura obrigatória (fail-closed se ausente/inválida).
        if (! $hasSignature) {
            return false;
        }

        $timestamp = $request->header('X-Webhook-Timestamp') ?: $request->header('X-BSPay-Timestamp');
        if (! is_string($timestamp) || ! ctype_digit($timestamp)) {
            return false;
        }
        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);
        $given = strtolower(trim($signature));
        if (str_starts_with($given, 'sha256=')) {
            $given = substr($given, 7);
        }

        return hash_equals($expected, $given);
    }

    /**
     * XPag: HMAC-SHA256 do corpo cru com client_secret → header X-Webhook-Signature (hex).
     *
     * @see https://xpag.global/en/docs/webhooks/
     */
    public static function verifyXpag(Request $request, ?int $tenantId): bool
    {
        $secret = self::clientSecret('xpag', $tenantId);
        if ($secret === null) {
            Log::warning('GatewayInboundWebhookAuth: XPag client_secret ausente', [
                'tenant_id' => $tenantId,
            ]);

            return false;
        }

        $signature = $request->header('X-Webhook-Signature');
        if (! is_string($signature) || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);
        $given = strtolower(trim($signature));
        if (str_starts_with($given, 'sha256=')) {
            $given = substr($given, 7);
        }

        return hash_equals($expected, $given);
    }

    /**
     * Versell: header X-Webhook-Secret configurado no registro do webhook.
     *
     * @see https://docs.versell.com.br/docs/webhooks
     */
    public static function verifyVersell(Request $request, ?int $tenantId): bool
    {
        $secret = self::webhookSecret('versell', $tenantId);
        if ($secret === null) {
            Log::warning('GatewayInboundWebhookAuth: Versell webhook_secret não configurado', [
                'tenant_id' => $tenantId,
            ]);

            return false;
        }

        $received = $request->header('X-Webhook-Secret');
        if (! is_string($received) || $received === '') {
            return false;
        }

        return hash_equals($secret, trim($received));
    }

    public static function verifyBspaySourceIp(Request $request): bool
    {
        if (filter_var(config('webhooks.bspay.skip_ip_check_in_testing', true), FILTER_VALIDATE_BOOLEAN)
            && app()->environment('testing')) {
            return true;
        }

        if (filter_var(config('webhooks.bspay.skip_ip_check', false), FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        $allowed = config('webhooks.bspay.source_ips', []);
        if (! is_array($allowed) || $allowed === []) {
            Log::warning('GatewayInboundWebhookAuth: BSPay source_ips vazio — rejeitando');

            return false;
        }

        $ip = trim((string) $request->ip());
        if ($ip === '') {
            return false;
        }

        foreach ($allowed as $entry) {
            $entry = trim((string) $entry);
            if ($entry !== '' && hash_equals($entry, $ip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mercado Pago (NEW-02 / P1.2 + residual): autenticação alinhada ao secret configurado.
     *
     * - Sem webhook_secret em nenhuma credencial MP → true (compat WL/IPN; paid só via reconfirm API).
     * - Com webhook_secret configurado → x-signature obrigatória e HMAC válido (ts/v1).
     * - Ausência ou invalidade de assinatura com secret → false (não contorna autenticação).
     *
     * @see https://www.mercadopago.com.br/developers/pt/docs/your-integrations/notifications/webhooks
     */
    public static function verifyMercadoPago(Request $request, ?int $tenantId = null): bool
    {
        $secrets = self::mercadopagoWebhookSecrets($tenantId);
        $xSignature = $request->header('x-signature') ?? $request->header('X-Signature');
        $hasSignature = is_string($xSignature) && trim($xSignature) !== '';

        if ($secrets === []) {
            if ($hasSignature) {
                Log::warning('GatewayInboundWebhookAuth: Mercado Pago x-signature presente sem webhook_secret configurado', [
                    'tenant_id' => $tenantId,
                ]);
            }

            // Sem secret: não há prova configurável; processamento segue dependendo de reconfirm.
            return true;
        }

        // Secret configurado ⇒ assinatura obrigatória (ausente = bypass indevido).
        if (! $hasSignature) {
            Log::warning('GatewayInboundWebhookAuth: Mercado Pago webhook_secret configurado sem x-signature', [
                'tenant_id' => $tenantId,
            ]);

            return false;
        }

        $parsed = self::parseMercadoPagoSignatureHeader($xSignature);
        if ($parsed === null) {
            return false;
        }

        $xRequestId = $request->header('x-request-id') ?? $request->header('X-Request-Id');
        $xRequestId = is_string($xRequestId) ? trim($xRequestId) : '';

        $dataId = self::mercadopagoDataIdFromRequest($request);
        $manifest = self::buildMercadoPagoManifest($dataId, $xRequestId, $parsed['ts']);

        if (! self::mercadopagoTimestampAcceptable($parsed['ts'])) {
            Log::warning('GatewayInboundWebhookAuth: Mercado Pago x-signature ts fora da tolerância', [
                'tenant_id' => $tenantId,
            ]);

            return false;
        }

        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $manifest, $secret);
            if (hash_equals($expected, $parsed['v1'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public static function mercadopagoWebhookSecrets(?int $preferTenantId = null): array
    {
        $seen = [];
        $out = [];

        $push = function (?string $secret) use (&$seen, &$out): void {
            if (! is_string($secret)) {
                return;
            }
            $secret = trim($secret);
            if ($secret === '' || isset($seen[$secret])) {
                return;
            }
            $seen[$secret] = true;
            $out[] = $secret;
        };

        if ($preferTenantId !== null) {
            $push(self::webhookSecret('mercadopago', $preferTenantId));
        }
        $push(self::webhookSecret('mercadopago', null));

        $query = GatewayCredential::query()
            ->where('gateway_slug', 'mercadopago')
            ->where('is_connected', true);
        foreach ($query->get() as $credential) {
            if (! $credential->isEnabledForPayments()) {
                continue;
            }
            $creds = $credential->getDecryptedCredentials();
            $secret = $creds['webhook_secret'] ?? null;
            $push(is_string($secret) ? $secret : null);
        }

        return $out;
    }

    /**
     * @return array{ts: string, v1: string}|null
     */
    public static function parseMercadoPagoSignatureHeader(string $header): ?array
    {
        $ts = null;
        $v1 = null;
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if ($part === '' || ! str_contains($part, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $part, 2));
            $k = strtolower($k);
            if ($k === 'ts') {
                $ts = $v;
            } elseif ($k === 'v1') {
                $v1 = strtolower($v);
            }
        }

        if (! is_string($ts) || $ts === '' || ! ctype_digit($ts)) {
            return null;
        }
        if (! is_string($v1) || $v1 === '' || ! ctype_xdigit($v1)) {
            return null;
        }

        return ['ts' => $ts, 'v1' => $v1];
    }

    public static function buildMercadoPagoManifest(string $dataId, string $requestId, string $ts): string
    {
        $parts = [];
        if ($dataId !== '') {
            $parts[] = 'id:'.$dataId;
        }
        if ($requestId !== '') {
            $parts[] = 'request-id:'.$requestId;
        }
        $parts[] = 'ts:'.$ts;

        return implode(';', $parts).';';
    }

    public static function mercadopagoDataIdFromRequest(Request $request): string
    {
        $fromQuery = $request->query('data.id');
        if (is_string($fromQuery) && $fromQuery !== '') {
            return self::normalizeMercadoPagoDataId($fromQuery);
        }

        $data = $request->input('data');
        if (is_array($data) && isset($data['id']) && $data['id'] !== null && $data['id'] !== '') {
            return self::normalizeMercadoPagoDataId((string) $data['id']);
        }

        $rootId = $request->input('id');
        $type = strtolower(trim((string) $request->input('type', '')));
        if ($rootId !== null && $rootId !== '' && ($type === 'payment' || $type === '')) {
            return self::normalizeMercadoPagoDataId((string) $rootId);
        }

        $topic = strtolower(trim((string) ($request->query('topic') ?? $request->input('topic') ?? '')));
        $queryId = $request->query('id') ?? $request->input('id');
        if ($topic === 'payment' && $queryId !== null && $queryId !== '') {
            return self::normalizeMercadoPagoDataId((string) $queryId);
        }

        return '';
    }

    public static function normalizeMercadoPagoDataId(string $dataId): string
    {
        $dataId = trim($dataId);
        // IDs alfanuméricos (ex.: ORD…) devem entrar em minúsculas no manifest.
        if ($dataId !== '' && preg_match('/[A-Za-z]/', $dataId) === 1) {
            return strtolower($dataId);
        }

        return $dataId;
    }

    public static function mercadopagoTimestampAcceptable(string $ts): bool
    {
        $tolerance = (int) config('webhooks.mercadopago.signature_tolerance_seconds', 900);
        if ($tolerance <= 0) {
            return true;
        }

        $value = (int) $ts;
        // MP documenta ts em segundos; tolerar milissegundos se valor for grande.
        if ($value > 1_000_000_000_000) {
            $value = (int) floor($value / 1000);
        }

        return abs(time() - $value) <= $tolerance;
    }

    /**
     * PushinPay: HMAC do corpo ou o header cadastrado no painel.
     * Sem webhook_secret a verificação falha (fail-closed).
     */
    public static function verifyPushinPay(Request $request, ?int $tenantId): bool
    {
        $secret = self::webhookSecret('pushinpay', $tenantId);
        if ($secret === null) {
            Log::warning('GatewayInboundWebhookAuth: pushinpay webhook_secret não configurado', [
                'tenant_id' => $tenantId,
            ]);

            return false;
        }

        if (self::verifyHmacSha256Body($request, 'pushinpay', $tenantId, 'X-Webhook-Signature', 'X-Signature')) {
            return true;
        }

        // Cobrança/saque: o painel só pede o valor, enviado em x-pushinpay-token.
        $headerName = self::credentialValue('pushinpay', $tenantId, 'webhook_header_name')
            ?? 'x-pushinpay-token';
        $given = $request->header($headerName);
        if (is_string($given) && hash_equals($secret, trim($given))) {
            return true;
        }

        // MED com URL cadastrada em Configurações › Webhooks: o painel envia Authorization.
        $authorization = $request->header('Authorization');
        if (! is_string($authorization) || trim($authorization) === '') {
            return false;
        }
        $authorization = trim($authorization);
        if (str_starts_with(strtolower($authorization), 'bearer ')) {
            $authorization = trim(substr($authorization, 7));
        }

        return $authorization !== '' && hash_equals($secret, $authorization);
    }

    private static function credentialValue(string $gatewaySlug, ?int $tenantId, string $key): ?string
    {
        $credential = GatewayCredential::resolveForPayment($tenantId, $gatewaySlug);
        if (! $credential) {
            return null;
        }
        $credentials = $credential->getDecryptedCredentials();
        $value = $credentials[$key] ?? null;
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    public static function webhookSecret(string $gatewaySlug, ?int $tenantId): ?string
    {
        $credential = GatewayCredential::resolveForPayment($tenantId, $gatewaySlug);
        if (! $credential) {
            return null;
        }
        $credentials = $credential->getDecryptedCredentials();
        $secret = $credentials['webhook_secret'] ?? null;
        if (! is_string($secret) || trim($secret) === '') {
            return null;
        }

        return trim($secret);
    }

    public static function clientSecret(string $gatewaySlug, ?int $tenantId): ?string
    {
        $credential = GatewayCredential::resolveForPayment($tenantId, $gatewaySlug);
        if (! $credential) {
            return null;
        }
        $credentials = $credential->getDecryptedCredentials();
        $secret = $credentials['client_secret'] ?? null;
        if (! is_string($secret) || trim($secret) === '') {
            return null;
        }

        return trim($secret);
    }
}
