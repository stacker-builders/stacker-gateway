<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\CajuPayAccount;
use App\Models\Setting;
use App\Models\User;
use App\Services\CajuPay\CajuPayAccountResolver;
use App\Services\PaymentService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Tests\TestCase;

class PixGoVakinhaGatewayOrderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
            ValidateCsrfToken::class,
        ]);
    }

    public function test_pixgo_and_vakinha_inherit_pix_order_when_not_defined(): void
    {
        Setting::set('gateway_order', [
            'pix' => ['efi', 'cajupay'],
            'card' => [],
            'boleto' => [],
            'pix_auto' => [],
            'pixgo' => [],
            'vakinha' => [],
        ], null);

        $ps = app(PaymentService::class);
        $pix = $ps->getGatewayOrderForMethod(null, 'pix');

        $this->assertSame($pix, $ps->getGatewayOrderForMethod(null, 'pixgo'));
        $this->assertSame($pix, $ps->getGatewayOrderForMethod(null, 'vakinha'));
        $this->assertSame('efi', $pix[0]);
    }

    public function test_dedicated_pixgo_and_vakinha_orders_are_independent_from_pix(): void
    {
        Setting::set('gateway_order', [
            'pix' => ['cajupay', 'efi'],
            'card' => [],
            'boleto' => [],
            'pix_auto' => [],
            'pixgo' => ['efi'],
            'vakinha' => ['woovi'],
        ], null);

        $ps = app(PaymentService::class);

        $this->assertSame('cajupay', $ps->getGatewayOrderForMethod(null, 'pix')[0]);
        $this->assertSame('efi', $ps->getGatewayOrderForMethod(null, 'pixgo')[0]);
        $this->assertSame('woovi', $ps->getGatewayOrderForMethod(null, 'vakinha')[0]);
        $this->assertContains('cajupay', $ps->getGatewayOrderForMethod(null, 'pixgo'));
    }

    public function test_inherited_pixgo_still_follows_merchant_pix_override(): void
    {
        $seller = User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
        ]);
        $seller->forceFill([
            'tenant_id' => $seller->id,
            'merchant_gateway_order' => [
                'pix' => ['efi', 'cajupay'],
            ],
        ])->save();

        Setting::set('gateway_order', [
            'pix' => ['cajupay', 'efi'],
            'card' => [],
            'boleto' => [],
            'pix_auto' => [],
        ], null);

        $ps = app(PaymentService::class);

        $this->assertSame('efi', $ps->getGatewayOrderForMethod((int) $seller->id, 'pixgo')[0]);
        $this->assertSame('efi', $ps->getGatewayOrderForMethod((int) $seller->id, 'vakinha')[0]);
    }

    public function test_dedicated_pixgo_order_is_not_overridden_by_merchant_pix(): void
    {
        $seller = User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
        ]);
        $seller->forceFill([
            'tenant_id' => $seller->id,
            'merchant_gateway_order' => [
                'pix' => ['cajupay'],
            ],
        ])->save();

        Setting::set('gateway_order', [
            'pix' => ['cajupay'],
            'card' => [],
            'boleto' => [],
            'pix_auto' => [],
            'pixgo' => ['efi'],
        ], null);

        $order = app(PaymentService::class)->getGatewayOrderForMethod((int) $seller->id, 'pixgo');

        $this->assertSame('efi', $order[0]);
    }

    public function test_admin_can_save_dedicated_pixgo_and_vakinha_priority(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);

        $this->actingAs($admin)->putJson(route('plataforma.financeiro.gateways.order'), [
            'gateway_order' => [
                'pix' => ['cajupay'],
                'card' => [],
                'boleto' => [],
                'pix_auto' => [],
                'pixgo' => ['efi'],
                'vakinha' => ['woovi'],
            ],
        ])->assertOk()->assertJsonPath('success', true);

        $saved = Setting::get('gateway_order', [], null);
        if (is_string($saved)) {
            $saved = json_decode($saved, true);
        }

        $this->assertSame(['efi'], $saved['pixgo']);
        $this->assertSame(['woovi'], $saved['vakinha']);

        $this->actingAs($admin)
            ->get(route('plataforma.financeiro.index', ['tab' => 'adquirentes']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Platform/Financial/Index')
                ->where('gateway_order.pixgo.0', 'efi')
                ->where('gateway_order.vakinha.0', 'woovi'));
    }

    public function test_saving_without_pixgo_keys_preserves_existing_priority(): void
    {
        Setting::set('gateway_order', [
            'pix' => ['cajupay'],
            'card' => [],
            'boleto' => [],
            'pix_auto' => [],
            'wallet' => ['cajupay'],
            'pixgo' => ['efi'],
            'vakinha' => ['woovi'],
        ], null);

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);

        $this->actingAs($admin)->putJson(route('plataforma.financeiro.gateways.order'), [
            'gateway_order' => [
                'pix' => ['efi'],
                'card' => [],
                'boleto' => [],
                'pix_auto' => [],
            ],
        ])->assertOk();

        $saved = Setting::get('gateway_order', [], null);
        if (is_string($saved)) {
            $saved = json_decode($saved, true);
        }

        $this->assertSame(['efi'], $saved['pix']);
        $this->assertSame(['efi'], $saved['pixgo']);
        $this->assertSame(['woovi'], $saved['vakinha']);
    }

    public function test_admin_can_clear_pixgo_priority_to_inherit_pix(): void
    {
        Setting::set('gateway_order', [
            'pix' => ['cajupay'],
            'card' => [],
            'boleto' => [],
            'pix_auto' => [],
            'pixgo' => ['efi'],
            'vakinha' => ['woovi'],
        ], null);

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);

        $this->actingAs($admin)->putJson(route('plataforma.financeiro.gateways.order'), [
            'gateway_order' => [
                'pix' => ['cajupay'],
                'card' => [],
                'boleto' => [],
                'pix_auto' => [],
                'pixgo' => [],
                'vakinha' => [],
            ],
        ])->assertOk();

        $ps = app(PaymentService::class);
        $this->assertSame(
            $ps->getGatewayOrderForMethod(null, 'pix'),
            $ps->getGatewayOrderForMethod(null, 'pixgo')
        );
        $this->assertSame(
            $ps->getGatewayOrderForMethod(null, 'pix'),
            $ps->getGatewayOrderForMethod(null, 'vakinha')
        );
    }

    public function test_cajupay_pixgo_account_falls_back_to_pix_when_unset(): void
    {
        $accounts = $this->seedCajuPayAccounts();
        $merchant = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $merchant->forceFill(['tenant_id' => $merchant->id])->save();

        Setting::set('cajupay_method_accounts', [
            'pix' => $accounts['secondary']->id,
            'card' => $accounts['default']->id,
            'boleto' => null,
            'pix_auto' => null,
            'pixgo' => null,
            'vakinha' => null,
        ], null);

        $resolver = app(CajuPayAccountResolver::class);

        $this->assertSame(
            $accounts['secondary']->id,
            $resolver->resolveForPayment((int) $merchant->id, 'pixgo')?->id
        );
        $this->assertSame(
            $accounts['secondary']->id,
            $resolver->resolveForPayment((int) $merchant->id, 'vakinha')?->id
        );
    }

    public function test_dedicated_cajupay_account_is_used_for_pixgo(): void
    {
        $accounts = $this->seedCajuPayAccounts();
        $merchant = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $merchant->forceFill(['tenant_id' => $merchant->id])->save();

        Setting::set('cajupay_method_accounts', [
            'pix' => $accounts['default']->id,
            'card' => $accounts['default']->id,
            'pixgo' => $accounts['secondary']->id,
            'vakinha' => $accounts['secondary']->id,
        ], null);

        $resolver = app(CajuPayAccountResolver::class);

        $this->assertSame(
            $accounts['default']->id,
            $resolver->resolveForPayment((int) $merchant->id, 'pix')?->id
        );
        $this->assertSame(
            $accounts['secondary']->id,
            $resolver->resolveForPayment((int) $merchant->id, 'pixgo')?->id
        );
        $this->assertSame(
            $accounts['secondary']->id,
            $resolver->resolveForPayment((int) $merchant->id, 'vakinha')?->id
        );
    }

    /**
     * @return array{default: CajuPayAccount, secondary: CajuPayAccount}
     */
    private function seedCajuPayAccounts(): array
    {
        $default = CajuPayAccount::create([
            'name' => 'Conta padrão',
            'is_default' => true,
            'is_connected' => true,
            'is_enabled' => true,
        ]);
        $default->setEncryptedCredentials([
            'public_key' => 'gpk_default',
            'secret_key' => 'gsk_default',
        ]);
        $default->save();

        $secondary = CajuPayAccount::create([
            'name' => 'Conta B',
            'is_default' => false,
            'is_connected' => true,
            'is_enabled' => true,
        ]);
        $secondary->setEncryptedCredentials([
            'public_key' => 'gpk_b',
            'secret_key' => 'gsk_b',
        ]);
        $secondary->save();

        return ['default' => $default, 'secondary' => $secondary];
    }
}
