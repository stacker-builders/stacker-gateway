<?php

namespace Tests\Feature;

use App\Models\GatewayCredential;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WooviWebhookChargePaidTest extends TestCase
{
    public function test_registration_probe_without_charge_returns_200(): void
    {
        $this->postJson('/webhooks/gateways/woovi', [
            'data_criacao' => '2024-01-23T20:32:14.429Z',
            'event' => 'OPENPIX:CHARGE_COMPLETED',
        ])->assertOk()->assertExactJson([]);
    }

    public function test_webhook_completes_order_when_charge_completed_and_api_confirms(): void
    {
        Http::fake([
            'https://api.woovi.com/api/openpix/v1/charge/*' => Http::response([
                'charge' => [
                    'transactionID' => 'woovi-charge-1',
                    'status' => 'COMPLETED',
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createTestProduct(['tenant_id' => 1]);

        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'woovi',
        ]);
        $cred->is_connected = true;
        $wooviSecret = 'woovi-whsec-test';
        $cred->setEncryptedCredentials([
            'app_id' => 'test-app-id',
            'from_pix_key' => 'test@example.com',
            'webhook_secret' => $wooviSecret,
        ]);
        $cred->save();

        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'pending',
            'amount' => 10,
            'email' => 'buyer@test.com',
            'gateway' => 'woovi',
            'gateway_id' => 'woovi-charge-1',
        ]);

        $response = $this->postSignedWooviWebhook([
            'event' => 'OPENPIX:CHARGE_COMPLETED',
            'charge' => [
                'transactionID' => 'woovi-charge-1',
                'correlationID' => 'corr-woovi-1',
                'status' => 'COMPLETED',
            ],
            'pix' => [
                'raw' => ['endToEndId' => 'E2EWOOVI1'],
            ],
        ], $wooviSecret);

        $response->assertOk()->assertJson(['received' => true]);
        $fresh = $order->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame('E2EWOOVI1', $fresh->metadata['woovi_end_to_end_id'] ?? null);
        $this->assertSame('corr-woovi-1', $fresh->metadata['woovi_correlation_id'] ?? null);

        GatewayCredential::query()->where('gateway_slug', 'woovi')->delete();
    }

    public function test_webhook_persists_woovi_payer_and_fills_pixgo_placeholder(): void
    {
        Http::fake([
            'https://api.woovi.com/api/openpix/v1/charge/*' => Http::response([
                'charge' => [
                    'transactionID' => 'woovi-charge-pixgo',
                    'status' => 'COMPLETED',
                ],
            ], 200),
        ]);

        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'woovi',
        ]);
        $cred->is_connected = true;
        $wooviSecret = 'woovi-whsec-test';
        $cred->setEncryptedCredentials([
            'app_id' => 'test-app-id',
            'from_pix_key' => 'test@example.com',
            'webhook_secret' => $wooviSecret,
        ]);
        $cred->save();

        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => null,
            'product_id' => null,
            'status' => 'pending',
            'amount' => 5,
            'email' => 'pixgo+3be3347b-6a1c-49f9-8f54-8b9f6d1d2a83@pixgo.local',
            'cpf' => null,
            'gateway' => 'woovi',
            'gateway_id' => 'woovi-charge-pixgo',
            'payment_method' => 'pix',
            'metadata' => [
                'source' => 'pixgo',
                'consumer_name' => 'Consumidor',
                'pixgo_placeholder_name' => true,
                'pixgo_placeholder_email' => true,
                'pixgo_placeholder_cpf' => true,
            ],
        ]);

        $response = $this->postSignedWooviWebhook([
            'event' => 'OPENPIX:CHARGE_COMPLETED',
            'charge' => [
                'transactionID' => 'woovi-charge-pixgo',
                'correlationID' => 'corr-woovi-pixgo',
                'status' => 'COMPLETED',
                'customer' => [
                    'name' => 'Consumidor',
                    'email' => 'pixgo+3be3347b-6a1c-49f9-8f54-8b9f6d1d2a83@pixgo.local',
                    'taxID' => [
                        'taxID' => '12345678909',
                        'type' => 'BR:CPF',
                    ],
                ],
                'payer' => [
                    'name' => 'Jamil Abrão Sobrinho',
                    'taxID' => [
                        'taxID' => '01578807611',
                        'type' => 'BR:CPF',
                    ],
                ],
            ],
            'pix' => [
                'endToEndId' => 'E18236120202612231644s0690281abe',
                'payer' => [
                    'name' => 'Jamil Abrão Sobrinho',
                    'taxID' => [
                        'taxID' => '01578807611',
                        'type' => 'BR:CPF',
                    ],
                ],
            ],
        ], $wooviSecret);

        $response->assertOk()->assertJson(['received' => true]);
        $fresh = $order->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame('01578807611', $fresh->cpf);
        $this->assertSame('Jamil Abrão Sobrinho', $fresh->metadata['consumer_name'] ?? null);
        $this->assertSame('Jamil Abrão Sobrinho', $fresh->metadata['pix_payer_name'] ?? null);
        $this->assertSame('01578807611', $fresh->metadata['pix_payer_document'] ?? null);
        $this->assertNotSame('12345678909', $fresh->cpf);

        GatewayCredential::query()->where('gateway_slug', 'woovi')->delete();
    }

    public function test_webhook_fills_vakinha_empty_cpf_from_woovi_payer(): void
    {
        Http::fake([
            'https://api.woovi.com/api/openpix/v1/charge/*' => Http::response([
                'charge' => [
                    'transactionID' => 'woovi-charge-vakinha',
                    'status' => 'COMPLETED',
                ],
            ], 200),
        ]);

        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'woovi',
        ]);
        $cred->is_connected = true;
        $wooviSecret = 'woovi-whsec-test';
        $cred->setEncryptedCredentials([
            'app_id' => 'test-app-id',
            'from_pix_key' => 'test@example.com',
            'webhook_secret' => $wooviSecret,
        ]);
        $cred->save();

        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => null,
            'product_id' => null,
            'status' => 'pending',
            'amount' => 20,
            'email' => 'doador@test.com',
            'cpf' => null,
            'gateway' => 'woovi',
            'gateway_id' => 'woovi-charge-vakinha',
            'payment_method' => 'pix',
            'metadata' => [
                'source' => 'vakinha',
                'consumer_name' => 'Maria Doadora',
                'vakinha_campaign_title' => 'Campanha Teste',
            ],
        ]);

        $response = $this->postSignedWooviWebhook([
            'event' => 'OPENPIX:CHARGE_COMPLETED',
            'charge' => [
                'transactionID' => 'woovi-charge-vakinha',
                'status' => 'COMPLETED',
                'payer' => [
                    'name' => 'Jamil Abrão Sobrinho',
                    'taxID' => [
                        'taxID' => '01578807611',
                        'type' => 'BR:CPF',
                    ],
                ],
            ],
        ], $wooviSecret);

        $response->assertOk()->assertJson(['received' => true]);
        $fresh = $order->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame('01578807611', $fresh->cpf);
        $this->assertSame('Maria Doadora', $fresh->metadata['consumer_name'] ?? null);
        $this->assertSame('Jamil Abrão Sobrinho', $fresh->metadata['pix_payer_name'] ?? null);
        $this->assertSame('01578807611', $fresh->metadata['pix_payer_document'] ?? null);

        GatewayCredential::query()->where('gateway_slug', 'woovi')->delete();
    }
}
