<?php

namespace Tests\Feature;

use App\Models\GatewayCredential;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PagarmeWebhookChargePaidTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $extra
     */
    private function seedPagarmeCredentials(string $secret = 'sk_test_pagarme', array $extra = []): GatewayCredential
    {
        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'pagarme',
        ]);
        $cred->is_connected = true;
        $cred->setEncryptedCredentials(array_merge([
            'secret_key' => $secret,
            'public_key' => 'pk_test_pagarme',
        ], $extra));
        $cred->save();

        return $cred;
    }

    private function createPendingPagarmeOrder(string $chargeId, int $tenantId = 1): Order
    {
        $user = User::factory()->create(['tenant_id' => $tenantId]);
        $product = $this->createTestProduct(['name' => 'Pagarme PIX', 'tenant_id' => $tenantId]);

        return Order::create([
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 6400,
            'email' => 'buyer@example.com',
            'payment_method' => 'pix',
            'gateway' => 'pagarme',
            'gateway_id' => $chargeId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function chargePaidPayload(string $chargeId): array
    {
        return [
            'id' => 'hook_test_v5_paid',
            'account' => [
                'id' => 'acc_test',
                'name' => 'Test Account',
            ],
            'type' => 'charge.paid',
            'created_at' => '2026-08-21T19:58:49.5077656Z',
            'data' => [
                'id' => $chargeId,
                'code' => 'ord_test_1451',
                'status' => 'paid',
                'payment_method' => 'pix',
                'amount' => 640000,
                'paid_amount' => 640000,
                'last_transaction' => [
                    'id' => 'tran_test_paid',
                    'status' => 'paid',
                    'transaction_type' => 'pix',
                    'success' => true,
                ],
                'order' => [
                    'id' => 'or_test_paid',
                    'code' => 'ord_test_1451',
                    'status' => 'paid',
                ],
            ],
        ];
    }

    private function fakeChargePaidApi(string $chargeId): void
    {
        Http::fake([
            'https://api.pagar.me/core/v5/charges/'.$chargeId => Http::response([
                'id' => $chargeId,
                'status' => 'paid',
                'last_transaction' => [
                    'status' => 'paid',
                    'transaction_type' => 'pix',
                ],
            ], 200),
        ]);
    }

    /** WL legado: sem webhook_secret, unsigned + reconfirmação API. */
    public function test_v5_charge_paid_without_hub_signature_completes_pending_order(): void
    {
        $chargeId = 'ch_test_v5_paid';
        $this->seedPagarmeCredentials();
        $order = $this->createPendingPagarmeOrder($chargeId);
        $this->fakeChargePaidApi($chargeId);

        $this->postJson('/webhooks/gateways/pagarme', $this->chargePaidPayload($chargeId))
            ->assertOk()
            ->assertJson(['received' => true]);

        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_invalid_hub_signature_with_api_secret_is_rejected(): void
    {
        $chargeId = 'ch_test_invalid_sig';
        $this->seedPagarmeCredentials('sk_test_pagarme');
        $this->createPendingPagarmeOrder($chargeId);

        $payload = $this->chargePaidPayload($chargeId);
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->call('POST', '/webhooks/gateways/pagarme', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => 'sha1=deadbeef',
        ], $raw)
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthorized']);
    }

    /** NEW-05: webhook_secret configurado ⇒ header obrigatório. */
    public function test_webhook_secret_configured_rejects_missing_hub_signature(): void
    {
        $chargeId = 'ch_test_missing_hub';
        $this->seedPagarmeCredentials('sk_test_pagarme', [
            'webhook_secret' => 'whsec_pagarme_test_secret',
        ]);
        $order = $this->createPendingPagarmeOrder($chargeId);
        $this->fakeChargePaidApi($chargeId);

        $this->postJson('/webhooks/gateways/pagarme', $this->chargePaidPayload($chargeId))
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthorized']);

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_webhook_secret_rejects_invalid_sha256_signature(): void
    {
        $chargeId = 'ch_test_bad_sha256';
        $this->seedPagarmeCredentials('sk_test_pagarme', [
            'webhook_secret' => 'whsec_pagarme_test_secret',
        ]);
        $order = $this->createPendingPagarmeOrder($chargeId);

        $payload = $this->chargePaidPayload($chargeId);
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->call('POST', '/webhooks/gateways/pagarme', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => 'sha256='.hash_hmac('sha256', $raw, 'wrong_secret'),
        ], $raw)
            ->assertUnauthorized();

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_webhook_secret_accepts_valid_sha256_and_completes(): void
    {
        $chargeId = 'ch_test_ok_sha256';
        $secret = 'whsec_pagarme_test_secret';
        $this->seedPagarmeCredentials('sk_test_pagarme', [
            'webhook_secret' => $secret,
        ]);
        $order = $this->createPendingPagarmeOrder($chargeId);
        $this->fakeChargePaidApi($chargeId);

        $payload = $this->chargePaidPayload($chargeId);
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256='.hash_hmac('sha256', $raw, $secret);

        $this->call('POST', '/webhooks/gateways/pagarme', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => $sig,
        ], $raw)
            ->assertOk()
            ->assertJson(['received' => true]);

        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_webhook_secret_accepts_legacy_sha1_prefix(): void
    {
        $chargeId = 'ch_test_ok_sha1';
        $secret = 'whsec_pagarme_sha1';
        $this->seedPagarmeCredentials('sk_test_pagarme', [
            'webhook_secret' => $secret,
        ]);
        $order = $this->createPendingPagarmeOrder($chargeId);
        $this->fakeChargePaidApi($chargeId);

        $payload = $this->chargePaidPayload($chargeId);
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha1='.hash_hmac('sha1', $raw, $secret);

        $this->call('POST', '/webhooks/gateways/pagarme', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => $sig,
        ], $raw)
            ->assertOk();

        $this->assertSame('completed', $order->fresh()->status);
    }

    /** Assinatura válida não autoriza paid se a API não confirmar. */
    public function test_valid_signature_without_api_paid_does_not_complete(): void
    {
        $chargeId = 'ch_test_api_not_paid';
        $secret = 'whsec_pagarme_reconfirm';
        $this->seedPagarmeCredentials('sk_test_pagarme', [
            'webhook_secret' => $secret,
        ]);
        $order = $this->createPendingPagarmeOrder($chargeId);

        Http::fake([
            'https://api.pagar.me/core/v5/charges/'.$chargeId => Http::response([
                'id' => $chargeId,
                'status' => 'pending',
                'last_transaction' => [
                    'status' => 'waiting_payment',
                    'transaction_type' => 'pix',
                ],
            ], 200),
        ]);

        $payload = $this->chargePaidPayload($chargeId);
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256='.hash_hmac('sha256', $raw, $secret);

        $this->call('POST', '/webhooks/gateways/pagarme', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => $sig,
        ], $raw)
            ->assertOk();

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_replay_of_valid_paid_webhook_is_idempotent(): void
    {
        $chargeId = 'ch_test_replay';
        $secret = 'whsec_pagarme_replay';
        $this->seedPagarmeCredentials('sk_test_pagarme', [
            'webhook_secret' => $secret,
        ]);
        $order = $this->createPendingPagarmeOrder($chargeId);
        $this->fakeChargePaidApi($chargeId);

        $payload = $this->chargePaidPayload($chargeId);
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256='.hash_hmac('sha256', $raw, $secret);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => $sig,
        ];

        $this->call('POST', '/webhooks/gateways/pagarme', [], [], [], $headers, $raw)->assertOk();
        $this->assertSame('completed', $order->fresh()->status);

        $this->call('POST', '/webhooks/gateways/pagarme', [], [], [], $headers, $raw)->assertOk();
        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_unknown_charge_does_not_mutate_other_orders(): void
    {
        $this->seedPagarmeCredentials('sk_test_pagarme', [
            'webhook_secret' => 'whsec_x',
        ]);
        $other = $this->createPendingPagarmeOrder('ch_other_kept');
        $payload = $this->chargePaidPayload('ch_unknown_missing');
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        // Sem pedido → early return before auth (não há tenant/credencial de pedido).
        $this->postJson('/webhooks/gateways/pagarme', $payload)
            ->assertOk()
            ->assertJson(['received' => true]);

        $this->assertSame('pending', $other->fresh()->status);
    }
}
