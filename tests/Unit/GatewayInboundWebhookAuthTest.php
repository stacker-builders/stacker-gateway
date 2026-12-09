<?php

namespace Tests\Unit;

use App\Models\GatewayCredential;
use App\Support\GatewayInboundWebhookAuth;
use Illuminate\Http\Request;
use Tests\TestCase;

class GatewayInboundWebhookAuthTest extends TestCase
{
    public function test_fail_closed_when_webhook_secret_missing(): void
    {
        $request = Request::create('/webhooks/gateways/asaas', 'POST', [], [], [], [], '{"payment":{"id":"pay_1"}}');

        $this->assertFalse(GatewayInboundWebhookAuth::verifyHmacSha256Body($request, 'asaas', 1, 'X-Webhook-Signature'));
        $this->assertFalse(GatewayInboundWebhookAuth::verifyAsaas($request, 1));
    }

    public function test_asaas_accepts_auth_token_header(): void
    {
        $secret = 'asaas-auth-token-32-chars-minimum';
        $credential = GatewayCredential::create([
            'tenant_id' => null,
            'gateway_slug' => 'asaas',
            'credentials' => '',
            'is_connected' => true,
        ]);
        $credential->setEncryptedCredentials(['webhook_secret' => $secret]);
        $credential->save();

        $body = '{"event":"PAYMENT_RECEIVED","payment":{"id":"pay_1"}}';
        $request = Request::create(
            '/webhooks/gateways/asaas',
            'POST',
            [],
            [],
            [],
            ['HTTP_ASAAS_ACCESS_TOKEN' => $secret],
            $body
        );

        $this->assertTrue(GatewayInboundWebhookAuth::verifyAsaas($request, 1));
    }

    public function test_asaas_rejects_wrong_auth_token(): void
    {
        $secret = 'asaas-auth-token-32-chars-minimum';
        $credential = GatewayCredential::create([
            'tenant_id' => null,
            'gateway_slug' => 'asaas',
            'credentials' => '',
            'is_connected' => true,
        ]);
        $credential->setEncryptedCredentials(['webhook_secret' => $secret]);
        $credential->save();

        $request = Request::create(
            '/webhooks/gateways/asaas',
            'POST',
            [],
            [],
            [],
            ['HTTP_ASAAS_ACCESS_TOKEN' => 'wrong-token'],
            '{"payment":{"id":"pay_1"}}'
        );

        $this->assertFalse(GatewayInboundWebhookAuth::verifyAsaas($request, 1));
    }

    public function test_accepts_valid_hmac_when_secret_configured(): void
    {
        $secret = 'test-webhook-secret';
        $credential = GatewayCredential::create([
            'tenant_id' => null,
            'gateway_slug' => 'pushinpay',
            'credentials' => '',
            'is_connected' => true,
        ]);
        $credential->setEncryptedCredentials(['webhook_secret' => $secret]);
        $credential->save();

        $body = '{"id":"tx_1","status":"paid"}';
        $signature = 'sha256='.hash_hmac('sha256', $body, $secret);
        $request = Request::create(
            '/webhooks/gateways/pushinpay',
            'POST',
            [],
            [],
            [],
            ['HTTP_X-Webhook-Signature' => $signature],
            $body
        );

        $this->assertTrue(GatewayInboundWebhookAuth::verifyHmacSha256Body($request, 'pushinpay', 1, 'X-Webhook-Signature'));
    }

    public function test_woovi_accepts_authorization_header_matching_webhook_secret(): void
    {
        $secret = 'woovi-authorization-token';
        $credential = GatewayCredential::create([
            'tenant_id' => null,
            'gateway_slug' => 'woovi',
            'credentials' => '',
            'is_connected' => true,
        ]);
        $credential->setEncryptedCredentials(['webhook_secret' => $secret]);
        $credential->save();

        $request = Request::create(
            '/webhooks/gateways/woovi',
            'POST',
            [],
            [],
            [],
            ['HTTP_AUTHORIZATION' => $secret],
            '{"event":"OPENPIX:CHARGE_COMPLETED","charge":{"status":"COMPLETED","transactionID":"tx_1"}}'
        );

        $this->assertTrue(GatewayInboundWebhookAuth::verifyWoovi($request, null));
    }

    public function test_woovi_fail_closed_when_webhook_secret_missing(): void
    {
        $request = Request::create(
            '/webhooks/gateways/woovi',
            'POST',
            [],
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'qualquer-token'],
            '{"event":"OPENPIX:CHARGE_COMPLETED","charge":{"status":"COMPLETED","transactionID":"tx_1"}}'
        );

        $this->assertFalse(GatewayInboundWebhookAuth::verifyWoovi($request, null));
    }

    public function test_bspay_allows_ip_origin_when_secret_missing(): void
    {
        // Em testing, skip_ip_check_in_testing=true; sem secret legado = allowlist oficial.
        $request = Request::create(
            '/webhooks/gateways/bspay',
            'POST',
            [],
            [],
            [],
            ['HTTP_X-BSPay-Event' => 'cashin.confirmed'],
            '{"data":{"transaction_id":"tx_1","status":"confirmed"}}'
        );

        $this->assertTrue(GatewayInboundWebhookAuth::verifyBspay($request, 1));
    }

    public function test_bspay_rejects_missing_signature_when_secret_configured(): void
    {
        $credential = GatewayCredential::create([
            'tenant_id' => null,
            'gateway_slug' => 'bspay',
            'credentials' => '',
            'is_connected' => true,
        ]);
        $credential->setEncryptedCredentials(['webhook_secret' => 'bspay-callback-secret']);
        $credential->save();

        $request = Request::create(
            '/webhooks/gateways/bspay',
            'POST',
            [],
            [],
            [],
            ['HTTP_X-BSPay-Event' => 'cashout.failed'],
            '{"data":{"transaction_id":"tx_1","status":"failed"}}'
        );

        $this->assertFalse(GatewayInboundWebhookAuth::verifyBspay($request, 1));
    }

    public function test_xpag_requires_hmac_with_client_secret(): void
    {
        $credential = GatewayCredential::create([
            'tenant_id' => null,
            'gateway_slug' => 'xpag',
            'credentials' => '',
            'is_connected' => true,
        ]);
        $credential->setEncryptedCredentials([
            'client_id' => 'cid',
            'client_secret' => 'xpag-client-secret',
        ]);
        $credential->save();

        $body = '{"type":"cashout","status":"failed","e2e":"E1","currency":"BRL"}';
        $bad = Request::create('/webhooks/gateways/xpag', 'POST', [], [], [], [], $body);
        $this->assertFalse(GatewayInboundWebhookAuth::verifyXpag($bad, null));

        $sig = hash_hmac('sha256', $body, 'xpag-client-secret');
        $ok = Request::create(
            '/webhooks/gateways/xpag',
            'POST',
            [],
            [],
            [],
            ['HTTP_X-WEBHOOK-SIGNATURE' => $sig],
            $body
        );
        $this->assertTrue(GatewayInboundWebhookAuth::verifyXpag($ok, null));
    }

    public function test_versell_requires_webhook_secret_header(): void
    {
        $credential = GatewayCredential::create([
            'tenant_id' => null,
            'gateway_slug' => 'versell',
            'credentials' => '',
            'is_connected' => true,
        ]);
        $credential->setEncryptedCredentials(['webhook_secret' => 'versell-whsec']);
        $credential->save();

        $body = '{"status":"FAILED","endToEndId":"E1"}';
        $bad = Request::create('/webhooks/gateways/versell/cashout', 'POST', [], [], [], [], $body);
        $this->assertFalse(GatewayInboundWebhookAuth::verifyVersell($bad, null));

        $ok = Request::create(
            '/webhooks/gateways/versell/cashout',
            'POST',
            [],
            [],
            [],
            ['HTTP_X-WEBHOOK-SECRET' => 'versell-whsec'],
            $body
        );
        $this->assertTrue(GatewayInboundWebhookAuth::verifyVersell($ok, null));
    }

    public function test_bspay_accepts_valid_hmac_and_timestamp(): void
    {
        $secret = 'bspay-callback-secret';
        $credential = GatewayCredential::create([
            'tenant_id' => null,
            'gateway_slug' => 'bspay',
            'credentials' => '',
            'is_connected' => true,
        ]);
        $credential->setEncryptedCredentials(['webhook_secret' => $secret]);
        $credential->save();

        $body = '{"data":{"transaction_id":"tx_1","status":"confirmed"}}';
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $body, $secret);
        $request = Request::create(
            '/webhooks/gateways/bspay',
            'POST',
            [],
            [],
            [],
            [
                'HTTP_X-BSPay-Signature' => $signature,
                'HTTP_X-BSPay-Timestamp' => $timestamp,
                'HTTP_X-BSPay-Event' => 'cashin.confirmed',
            ],
            $body
        );

        $this->assertTrue(GatewayInboundWebhookAuth::verifyBspay($request, 1));
    }

    public function test_bspay_rejects_stale_timestamp(): void
    {
        $secret = 'bspay-callback-secret';
        $credential = GatewayCredential::create([
            'tenant_id' => null,
            'gateway_slug' => 'bspay',
            'credentials' => '',
            'is_connected' => true,
        ]);
        $credential->setEncryptedCredentials(['webhook_secret' => $secret]);
        $credential->save();

        $body = '{"data":{"transaction_id":"tx_1"}}';
        $signature = hash_hmac('sha256', $body, $secret);
        $request = Request::create(
            '/webhooks/gateways/bspay',
            'POST',
            [],
            [],
            [],
            [
                'HTTP_X-BSPay-Signature' => $signature,
                'HTTP_X-BSPay-Timestamp' => (string) (time() - 400),
            ],
            $body
        );

        $this->assertFalse(GatewayInboundWebhookAuth::verifyBspay($request, 1));
    }
}
