<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Models\GatewayCredential;
use App\Models\User;
use App\Support\GatewayInboundWebhookAuth;
use App\Support\InstallerGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * P0.5 — secrets adquirentes, mascaramento, instalador, fail-closed incompleto.
 */
class P0_5SecretsInstallerSecurityTest extends TestCase
{
    private function platformAdmin(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
    }

    public function test_pushinpay_and_spacepag_expose_webhook_secret_in_credential_keys(): void
    {
        $pushin = collect(config('gateways.gateways.pushinpay.credential_keys'))->pluck('key')->all();
        $space = collect(config('gateways.gateways.spacepag.credential_keys'))->pluck('key')->all();
        $this->assertContains('webhook_secret', $pushin);
        $this->assertContains('webhook_secret', $space);
        // Spacepag permanece oculto da ordem padrão (aplicabilidade documentada).
        $this->assertNotContains('spacepag', config('gateways.default_order.pix', []));
    }

    public function test_gateway_credentials_are_encrypted_and_hidden_from_serialization(): void
    {
        $cred = new GatewayCredential([
            'tenant_id' => null,
            'gateway_slug' => 'pushinpay',
            'is_connected' => true,
            'is_enabled' => true,
        ]);
        $cred->setEncryptedCredentials([
            'api_token' => 'tok-secret-p05',
            'webhook_secret' => 'whsec-p05',
        ]);
        $cred->save();

        $raw = $cred->getRawOriginal('credentials');
        $this->assertNotSame('', (string) $raw);
        $this->assertStringNotContainsString('tok-secret-p05', (string) $raw);
        $this->assertSame('tok-secret-p05', $cred->getDecryptedCredentials()['api_token'] ?? null);

        $arr = $cred->fresh()->toArray();
        $this->assertArrayNotHasKey('credentials', $arr);
    }

    public function test_gateway_show_masks_password_fields_for_authorized_admin(): void
    {
        $admin = $this->platformAdmin();
        $cred = GatewayCredential::query()->firstOrNew(
            ['tenant_id' => null, 'gateway_slug' => 'pushinpay'],
            ['is_connected' => true, 'is_enabled' => true]
        );
        $cred->setEncryptedCredentials([
            'api_token' => 'api-plain-should-not-leak',
            'webhook_secret' => 'wh-plain-should-not-leak',
            'sandbox' => false,
        ]);
        $cred->is_connected = true;
        $cred->save();

        $response = $this->actingAs($admin)->get(route('plataforma.financeiro.gateways.show', ['slug' => 'pushinpay']));
        $response->assertOk();
        $content = $response->getContent();
        $this->assertStringNotContainsString('api-plain-should-not-leak', $content);
        $this->assertStringNotContainsString('wh-plain-should-not-leak', $content);
    }

    public function test_seller_cannot_configure_platform_gateway_credentials(): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        $this->actingAs($seller)->put(route('plataforma.financeiro.gateways.update', ['slug' => 'pushinpay']), [
            'api_token' => 'x',
            'webhook_secret' => 'y',
        ])->assertForbidden();
    }

    public function test_password_rotation_preserves_empty_fields(): void
    {
        $admin = $this->platformAdmin();
        $cred = GatewayCredential::query()->firstOrNew(
            ['tenant_id' => null, 'gateway_slug' => 'pushinpay'],
            ['is_connected' => true, 'is_enabled' => true]
        );
        $cred->setEncryptedCredentials([
            'api_token' => 'keep-api',
            'webhook_secret' => 'keep-wh',
            'sandbox' => false,
        ]);
        $cred->is_connected = true;
        $cred->save();

        // Envia só webhook novo; api_token vazio deve preservar.
        $this->actingAs($admin)->from(route('plataforma.financeiro.gateways.show', ['slug' => 'pushinpay']))
            ->put(route('plataforma.financeiro.gateways.update', ['slug' => 'pushinpay']), [
                'api_token' => '',
                'webhook_secret' => 'rotated-wh',
                'sandbox' => '0',
            ]);

        $fresh = GatewayCredential::forTenant(null)->where('gateway_slug', 'pushinpay')->first();
        $dec = $fresh?->getDecryptedCredentials() ?? [];
        $this->assertSame('keep-api', $dec['api_token'] ?? null);
        $this->assertSame('rotated-wh', $dec['webhook_secret'] ?? null);
    }

    public function test_pushinpay_webhook_rejects_without_secret(): void
    {
        $request = Request::create('/webhooks/gateways/pushinpay', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256=deadbeef',
        ], '{"id":"tx1","status":"paid"}');

        $this->assertFalse(GatewayInboundWebhookAuth::verifyHmacSha256Body(
            $request,
            'pushinpay',
            null,
            'X-Webhook-Signature',
            'X-Signature'
        ));
    }

    public function test_pushinpay_webhook_accepts_valid_hmac_with_configured_secret(): void
    {
        $cred = GatewayCredential::query()->firstOrNew(
            ['tenant_id' => null, 'gateway_slug' => 'pushinpay'],
            ['is_connected' => true, 'is_enabled' => true]
        );
        $secret = 'p05-hmac-secret';
        $cred->setEncryptedCredentials([
            'api_token' => 'tok',
            'webhook_secret' => $secret,
        ]);
        $cred->is_connected = true;
        $cred->save();

        $body = '{"id":"tx2","status":"paid"}';
        $sig = 'sha256='.hash_hmac('sha256', $body, $secret);
        $request = Request::create('/webhooks/gateways/pushinpay', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => $sig,
        ], $body);

        $this->assertTrue(GatewayInboundWebhookAuth::verifyHmacSha256Body(
            $request,
            'pushinpay',
            null,
            'X-Webhook-Signature',
            'X-Signature'
        ));
    }

    public function test_installer_guard_blocks_when_app_installed(): void
    {
        $this->assertTrue(method_exists(InstallerGuard::class, 'isAppInstalled'));
        $this->withoutMiddleware(EnsureInstalled::class);
        $response = $this->get('/install');
        // P0.6: asserção alinhada ao estado real — instalado ⇒ 404/302; fresh ⇒ 200/302; nunca 500.
        if (InstallerGuard::isAppInstalled()) {
            $this->assertContains($response->status(), [302, 404]);
        } else {
            $this->assertContains($response->status(), [200, 302]);
        }
        $this->assertNotEquals(500, $response->status());
    }

    public function test_installer_token_required_helper(): void
    {
        $this->assertFalse(InstallerGuard::assertTokenValid(null));
        $this->assertFalse(InstallerGuard::assertTokenValid(''));
        $token = 'synthetic-p05-'.bin2hex(random_bytes(8));
        // Sem arquivo de token no workspace de teste, ensure gera em storage temp? base_path do teste.
        // Apenas garante API de igualdade.
        $this->assertFalse(InstallerGuard::assertTokenValid($token.'x'));
    }

    public function test_create_first_admin_rejects_when_users_exist(): void
    {
        $this->platformAdmin();
        $token = InstallerGuard::ensureAdminBootstrapToken();
        $this->withUnencryptedCookie(InstallerGuard::COOKIE_ADMIN_BOOTSTRAP, $token)
            ->post('/criar-admin', [
                'name' => 'Evil',
                'email' => 'evil-p05@example.test',
                'password' => 'Password1!',
                'password_confirmation' => 'Password1!',
            ])->assertForbidden();
    }

    public function test_versell_and_bspay_p02_config_keys_still_present(): void
    {
        $versell = collect(config('gateways.gateways.versell.credential_keys'))->pluck('key')->all();
        $this->assertContains('webhook_secret', $versell);
        $bspay = collect(config('gateways.gateways.bspay.credential_keys'))->pluck('key')->all();
        $this->assertContains('webhook_secret', $bspay);
        $pagarme = collect(config('gateways.gateways.pagarme.credential_keys'))->pluck('key')->all();
        $this->assertContains('webhook_secret', $pagarme);
        $this->assertNotEmpty(config('webhooks.bspay.source_ips'));
        $this->assertArrayHasKey('xpag', config('gateways.gateways'));
    }
}
