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
