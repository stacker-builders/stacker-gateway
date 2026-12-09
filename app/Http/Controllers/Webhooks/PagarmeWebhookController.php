<?php

namespace App\Http\Controllers\Webhooks;

use App\Gateways\GatewayRegistry;
use App\Http\Controllers\Controller;
use App\Models\GatewayCredential;
use App\Models\Order;
use App\Support\PaymentWebhookDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PagarmeWebhookController extends Controller
{
    private const SLUG = 'pagarme';

    /**
     * POST /webhooks/gateways/pagarme — payload com "type" e "data" (API v5).
     *
     * NEW-05 / P1.5: se `webhook_secret` estiver configurado, X-Hub-Signature é obrigatória.
     * Sem webhook_secret: aceita unsigned (protocolo v5 comum) e confirma paid via GET /charges/{id}.
     *
     * @see https://docs.pagar.me/reference/exemplo-de-webhook-1
     */
    public function handle(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $payload = $request->all();

        $chargeId = $this->resolveChargeId($payload);
        if ($chargeId === null || $chargeId === '') {
            return response()->json(['received' => true]);
        }

        $order = Order::where('gateway', self::SLUG)->where('gateway_id', $chargeId)->first();
        if (! $order) {
            Log::debug('PagarmeWebhook: order not found', ['gateway_id' => $chargeId]);

            return response()->json(['received' => true]);
        }

        $credential = GatewayCredential::resolveForPayment($order->tenant_id, self::SLUG);
        $hubHeader = $request->header('X-Hub-Signature') ?? $request->header('x-hub-signature');

        if ($credential) {
            $credentials = $credential->getDecryptedCredentials();
            $webhookSecret = trim((string) ($credentials['webhook_secret'] ?? ''));
            $apiSecret = trim((string) ($credentials['secret_key'] ?? ''));

            if ($webhookSecret !== '') {
                // Secret de assinatura do painel → header obrigatório (fail-closed).
                if (! $this->verifyHubSignature($raw, $hubHeader, $webhookSecret)) {
                    Log::warning('PagarmeWebhook: webhook_secret configurado e assinatura ausente/inválida', [
                        'tenant_id' => $order->tenant_id,
                    ]);

                    return response()->json(['message' => 'Unauthorized'], 401);
                }
            } elseif ($apiSecret !== '' && is_string($hubHeader) && trim($hubHeader) !== '') {
                // Legado v4: se o header vier, validar com secret_key (não abrir bypass por HMAC forjado).
                if (! $this->verifyHubSignature($raw, $hubHeader, $apiSecret)) {
                    return response()->json(['message' => 'Unauthorized'], 401);
                }
            }
        }

        $type = (string) ($payload['type'] ?? '');

        if (str_contains($type, 'refunded')) {
            PaymentWebhookDispatcher::dispatch(self::SLUG, $chargeId, 'order.refunded', 'refunded', is_array($payload) ? $payload : []);

            return response()->json(['received' => true]);
        }

        $event = 'order.pending';
        $status = 'pending';

        if ($credential) {
            $credentials = $credential->getDecryptedCredentials();
            $driver = GatewayRegistry::driver(self::SLUG);
            if (! empty($credentials) && $driver) {
                $apiStatus = $driver->getTransactionStatus($chargeId, $credentials);
                if ($apiStatus === 'paid') {
                    $event = 'order.paid';
                    $status = 'paid';
                } elseif ($apiStatus === 'cancelled') {
                    $event = 'order.cancelled';
                    $status = 'cancelled';
                }
            }
        }

        if (str_contains($type, 'payment_failed')) {
            $event = 'order.rejected';
            $status = 'rejected';
        }

        PaymentWebhookDispatcher::dispatch(self::SLUG, $chargeId, $event, $status, is_array($payload) ? $payload : []);

        return response()->json(['received' => true]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveChargeId(array $payload): ?string
    {
        $type = (string) ($payload['type'] ?? '');
        $data = $payload['data'] ?? null;
        if (! is_array($data)) {
            return null;
        }

        $id = $data['id'] ?? null;
        if (is_string($id) && str_starts_with($id, 'ch_')) {
            return $id;
        }

        if (str_starts_with($type, 'charge.') && is_string($id) && $id !== '') {
            return $id;
        }

        $charges = $data['charges'] ?? null;
        if (is_array($charges) && $charges !== []) {
            $first = $charges[0];
            if (is_array($first)) {
                $cid = $first['id'] ?? null;
                if (is_string($cid) && str_starts_with($cid, 'ch_')) {
                    return $cid;
                }
            }
        }

        return null;
    }

    /**
     * Valida X-Hub-Signature. V5: HMAC-SHA256; legado v4: HMAC-SHA1.
     * Header ausente ou secret vazio → false (o caller decide fail-closed vs unsigned).
     */
    private function verifyHubSignature(string $rawBody, mixed $header, string $secret): bool
    {
        $secret = trim($secret);
        if ($secret === '') {
            return false;
        }

        if (! is_string($header) || trim($header) === '') {
            return false;
        }

        $sig = trim($header);
        $algo = 'sha1';
        if (preg_match('/^sha256=(.+)$/i', $sig, $m)) {
            $algo = 'sha256';
            $sig = trim($m[1]);
        } elseif (preg_match('/^sha1=(.+)$/i', $sig, $m)) {
            $sig = trim($m[1]);
        }

        $expected = hash_hmac($algo, $rawBody, $secret, false);
        if (hash_equals(strtolower($expected), strtolower($sig))) {
            return true;
        }

        // Alguns painéis enviam hex sem prefixo com SHA-256 (v5).
        if ($algo === 'sha1') {
            $expected256 = hash_hmac('sha256', $rawBody, $secret, false);
            if (hash_equals(strtolower($expected256), strtolower($sig))) {
                return true;
            }
        }

        Log::warning('PagarmeWebhook: invalid X-Hub-Signature');

        return false;
    }
}
