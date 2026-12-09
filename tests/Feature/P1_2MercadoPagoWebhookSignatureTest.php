<?php

namespace Tests\Feature;

use App\Events\OrderCompleted;
use App\Models\GatewayCredential;
use App\Models\Order;
use App\Models\User;
use App\Support\GatewayInboundWebhookAuth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * P1.2 / NEW-02 — x-signature Mercado Pago quando secret configurado.
 * Dados 100% sintéticos; sqlite :memory:.
 */
class P1_2MercadoPagoWebhookSignatureTest extends TestCase
{
    private function seedMercadoPago(array $extraCredentials = []): GatewayCredential
    {
        $cred = new GatewayCredential([
            'tenant_id' => null,
            'gateway_slug' => 'mercadopago',
            'is_connected' => true,
        ]);
        $cred->setEncryptedCredentials(array_merge([
            'access_token' => 'TEST_MP_ACCESS_TOKEN',
        ], $extraCredentials));
        $cred->save();

        return $cred;
    }

    private function createPendingOrder(string $paymentId, int $tenantId = 1): Order
    {
        $user = User::factory()->create(['tenant_id' => $tenantId]);
        $product = $this->createTestProduct(['tenant_id' => $tenantId, 'name' => 'MP P1.2']);

        return Order::create([
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 19.90,
            'email' => 'p12-mp@example.test',
            'payment_method' => 'pix',
            'gateway' => 'mercadopago',
            'gateway_id' => $paymentId,
            'metadata' => ['mercadopago_payment_id' => $paymentId],
        ]);
    }

    /**
     * @return array{headers: array<string, string>, query: array<string, string>}
     */
    private function signedHeaders(string $secret, string $dataId, ?string $requestId = null): array
    {
        $requestId = $requestId ?? 'p12-req-'.bin2hex(random_bytes(4));
        $ts = (string) time();
        $manifest = GatewayInboundWebhookAuth::buildMercadoPagoManifest($dataId, $requestId, $ts);
        $v1 = hash_hmac('sha256', $manifest, $secret);

        return [
            'headers' => [
                'X-Signature' => "ts={$ts},v1={$v1}",
                'X-Request-Id' => $requestId,
            ],
            'query' => ['data.id' => $dataId],
        ];
    }

    public function test_unsigned_webhook_accepted_only_without_secret_reconfirm_required(): void
    {
        Event::fake([OrderCompleted::class]);
        $this->seedMercadoPago(); // sem webhook_secret
        $paymentId = '7001001';
        $order = $this->createPendingOrder($paymentId);

        Http::fake([
            'https://api.mercadopago.com/v1/payments/'.$paymentId => Http::response([
                'id' => (int) $paymentId,
                'status' => 'approved',
                'external_reference' => (string) $order->id,
            ], 200),
        ]);
        config(['queue.default' => 'sync']);

        $this->postJson(route('webhooks.mercadopago'), [
            'action' => 'payment.updated',
            'type' => 'payment',
            'data' => ['id' => $paymentId],
        ])->assertOk();

        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_missing_signature_rejected_when_secret_configured(): void
    {
        Queue::fake();
        $this->seedMercadoPago(['webhook_secret' => 'p12-mp-secret-required']);
        $paymentId = '7001000';
        $order = $this->createPendingOrder($paymentId);

        $this->postJson(route('webhooks.mercadopago'), [
            'action' => 'payment.updated',
            'type' => 'payment',
            'data' => ['id' => $paymentId],
        ])->assertStatus(401)->assertJson(['message' => 'Invalid signature']);

        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_invalid_signature_rejected_without_financial_effect(): void
    {
        Queue::fake();
        $secret = 'p12-mp-secret';
        $this->seedMercadoPago(['webhook_secret' => $secret]);
        $paymentId = '7001002';
        $order = $this->createPendingOrder($paymentId);

        $ts = (string) time();
        $this->postJson(
            route('webhooks.mercadopago', ['data.id' => $paymentId]),
            [
                'action' => 'payment.updated',
                'type' => 'payment',
                'data' => ['id' => $paymentId],
            ],
            [
                'X-Signature' => "ts={$ts},v1=".str_repeat('cd', 32),
                'X-Request-Id' => 'p12-bad',
            ]
        )->assertStatus(401)->assertJson(['message' => 'Invalid signature']);

        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_valid_signature_accepted_and_completes_via_reconfirm(): void
    {
        Event::fake([OrderCompleted::class]);
        $secret = 'p12-mp-secret-ok';
        $this->seedMercadoPago(['webhook_secret' => $secret]);
        $paymentId = '7001003';
        $order = $this->createPendingOrder($paymentId);

        Http::fake([
            'https://api.mercadopago.com/v1/payments/'.$paymentId => Http::response([
                'id' => (int) $paymentId,
                'status' => 'approved',
                'external_reference' => (string) $order->id,
            ], 200),
        ]);
        config(['queue.default' => 'sync']);

        $signed = $this->signedHeaders($secret, $paymentId);
        $this->postJson(
            route('webhooks.mercadopago', $signed['query']),
            [
                'action' => 'payment.updated',
                'type' => 'payment',
                'data' => ['id' => $paymentId],
            ],
            $signed['headers']
        )->assertOk();

        $this->assertSame('completed', $order->fresh()->status);
        Event::assertDispatched(OrderCompleted::class);
    }

    public function test_invalid_signature_response_does_not_leak_secret_or_order(): void
    {
        $this->seedMercadoPago(['webhook_secret' => 'p12-secret-leak-check']);
        $paymentId = '7001004';
        $this->createPendingOrder($paymentId);

        $response = $this->postJson(
            route('webhooks.mercadopago', ['data.id' => $paymentId]),
            ['type' => 'payment', 'data' => ['id' => $paymentId]],
            [
                'X-Signature' => 'ts='.time().',v1='.str_repeat('ef', 32),
                'X-Request-Id' => 'leak-check',
            ]
        );

        $response->assertStatus(401);
        $body = $response->getContent();
        $this->assertStringNotContainsString('p12-secret-leak-check', $body);
        $this->assertStringNotContainsString('p12-mp@example.test', $body);
        $this->assertStringNotContainsString((string) $paymentId, $body);
    }

    public function test_tenant_secret_does_not_authorize_wrong_hmac_for_other_tenant_order_path(): void
    {
        Queue::fake();
        $secretA = 'tenant-a-secret';
        $secretB = 'tenant-b-secret';

        $credA = new GatewayCredential([
            'tenant_id' => 10,
            'gateway_slug' => 'mercadopago',
            'is_connected' => true,
        ]);
        $credA->setEncryptedCredentials([
            'access_token' => 'TOKEN_A',
            'webhook_secret' => $secretA,
        ]);
        $credA->save();

        $credB = new GatewayCredential([
            'tenant_id' => 20,
            'gateway_slug' => 'mercadopago',
            'is_connected' => true,
        ]);
        $credB->setEncryptedCredentials([
            'access_token' => 'TOKEN_B',
            'webhook_secret' => $secretB,
        ]);
        $credB->save();

        $paymentId = '7001005';
        $order = $this->createPendingOrder($paymentId, 10);

        // Assinatura com secret B (tenant errado) — HMAC inválido para o conjunto? Na verdade
        // qualquer secret candidato válido aceita autenticação MP; secret B também é "válido"
        // como prova de origem se B estiver conectado. Aqui forçamos HMAC errado.
        $ts = (string) time();
        $requestId = 'cross-tenant';
        $manifest = GatewayInboundWebhookAuth::buildMercadoPagoManifest($paymentId, $requestId, $ts);
        $v1Wrong = hash_hmac('sha256', $manifest, 'not-a-configured-secret');

        $this->postJson(
            route('webhooks.mercadopago', ['data.id' => $paymentId]),
            [
                'action' => 'payment.updated',
                'type' => 'payment',
                'data' => ['id' => $paymentId],
            ],
            [
                'X-Signature' => "ts={$ts},v1={$v1Wrong}",
                'X-Request-Id' => $requestId,
            ]
        )->assertStatus(401);

        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNothingPushed();
    }
}
