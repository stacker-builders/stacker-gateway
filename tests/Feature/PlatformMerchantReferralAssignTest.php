<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Models\Order;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Services\Platform\PlatformTotpService;
use App\Services\Withdrawal\WithdrawalPolicyService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\GeneratesTotpCodes;
use Tests\TestCase;

class PlatformMerchantReferralAssignTest extends TestCase
{
    use GeneratesTotpCodes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            ValidateCsrfToken::class,
        ]);
    }

    private function enableTotp(User $user): string
    {
        $setup = PlatformTotpService::beginEnrollment($user->fresh());
        $code = $this->totpCodeForSecret($setup['secret']);
        $this->assertTrue(PlatformTotpService::confirmEnrollment($user->fresh(), $code));

        return $setup['secret'];
    }

    private function seller(array $attrs = []): User
    {
        $user = User::factory()->create(array_merge([
            'role' => User::ROLE_INFOPRODUTOR,
            'account_status' => 'approved',
        ], $attrs));
        $user->forceFill(['tenant_id' => $user->id])->save();

        return $user->fresh();
    }

    public function test_edit_page_exposes_referred_by_field(): void
    {
        if (! Schema::hasColumn('users', 'referred_by_user_id')) {
            $this->markTestSkipped('referral columns missing');
        }

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        $seller = $this->seller(['email' => 'sem-indicacao@example.com']);

        $this->actingAs($admin)
            ->get(route('plataforma.usuarios.edit', $seller))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Platform/Users/Edit')
                ->where('merchant.referral_attribution_enabled', true)
                ->where('merchant.referred_by', null));
    }

    public function test_referrer_change_requires_admin_totp_and_ignores_operation_pin(): void
    {
        if (! Schema::hasColumn('users', 'referred_by_user_id')) {
            $this->markTestSkipped('referral columns missing');
        }

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        WithdrawalPolicyService::setManualApprovalPin('246810');

        $referrer = $this->seller(['name' => 'Indicador', 'email' => 'indicador@example.com']);
        $referred = $this->seller(['name' => 'Indicado', 'email' => 'indicado@example.com']);

        $this->actingAs($admin)
            ->put(route('plataforma.usuarios.update', $referred), [
                'name' => 'Indicado',
                'email' => 'indicado@example.com',
                'referred_by_user_id' => $referrer->id,
                'manual_approval_pin' => '246810',
            ])
            ->assertSessionHasErrors('referred_by_user_id');

        $this->assertNull($referred->fresh()->referred_by_user_id);
    }

    public function test_admin_with_totp_can_assign_referrer_when_missing(): void
    {
        if (! Schema::hasColumn('users', 'referred_by_user_id')) {
            $this->markTestSkipped('referral columns missing');
        }

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        $secret = $this->enableTotp($admin);
        // actingAs usa a instância em memória; isEnabledFor exige totp_* após enrollment.
        $admin = $admin->fresh();
        $referrer = $this->seller(['name' => 'Indicador', 'email' => 'indicador-ok@example.com']);
        $referred = $this->seller(['name' => 'Indicado', 'email' => 'indicado-ok@example.com']);

        $this->actingAs($admin)
            ->put(route('plataforma.usuarios.update', $referred), [
                'name' => 'Indicado atualizado',
                'email' => 'indicado-ok@example.com',
                'referred_by_user_id' => $referrer->id,
            ])
            ->assertSessionHasErrors('totp_code');

        $this->assertNull($referred->fresh()->referred_by_user_id);
        $this->assertSame('Indicado', $referred->fresh()->name);

        $this->actingAs($admin)
            ->put(route('plataforma.usuarios.update', $referred), [
                'name' => 'Indicado atualizado',
                'email' => 'indicado-ok@example.com',
                'referred_by_user_id' => $referrer->id,
                'totp_code' => $this->totpCodeForSecret($secret),
            ])
            ->assertRedirect(route('plataforma.usuarios.show', $referred));

        $referred->refresh();
        $this->assertSame($referrer->id, (int) $referred->referred_by_user_id);
        $this->assertNotNull($referred->referred_at);
        $this->assertSame('Indicado atualizado', $referred->name);
    }

    public function test_unchanged_referrer_does_not_require_totp(): void
    {
        if (! Schema::hasColumn('users', 'referred_by_user_id')) {
            $this->markTestSkipped('referral columns missing');
        }

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        $referrer = $this->seller();
        $referred = $this->seller(['name' => 'Ja indicado', 'email' => 'ja-indicado@example.com']);
        $referred->forceFill([
            'referred_by_user_id' => $referrer->id,
            'referred_at' => now()->subDay(),
        ])->save();

        $this->actingAs($admin)
            ->put(route('plataforma.usuarios.update', $referred), [
                'name' => 'Ja indicado editado',
                'email' => 'ja-indicado@example.com',
                'referred_by_user_id' => $referrer->id,
            ])
            ->assertRedirect(route('plataforma.usuarios.show', $referred));

        $referred->refresh();
        $this->assertSame('Ja indicado editado', $referred->name);
        $this->assertSame($referrer->id, (int) $referred->referred_by_user_id);
    }

    public function test_search_referrers_excludes_the_merchant_being_edited(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        $referrer = $this->seller(['name' => 'Busca Indicador Unico', 'email' => 'busca-indicador-unico@example.com']);
        $referred = $this->seller(['name' => 'Busca Indicador Unico Alvo', 'email' => 'busca-alvo-unico@example.com']);

        $this->actingAs($admin)
            ->get(route('plataforma.usuarios.search-referrers', [
                'q' => 'Busca Indicador Unico',
                'exclude' => $referred->id,
            ]))
            ->assertOk()
            ->assertJsonFragment(['id' => $referrer->id, 'email' => 'busca-indicador-unico@example.com'])
            ->assertJsonMissing(['email' => 'busca-alvo-unico@example.com']);
    }

    public function test_swap_with_open_commission_requires_force_and_totp(): void
    {
        if (! Schema::hasColumn('users', 'referred_by_user_id') || ! Schema::hasTable('referral_commissions')) {
            $this->markTestSkipped('referral tables missing');
        }

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        $secret = $this->enableTotp($admin);
        $admin = $admin->fresh();
        $current = $this->seller(['email' => 'indicador-atual@example.com']);
        $next = $this->seller(['email' => 'indicador-novo@example.com']);
        $referred = $this->seller(['email' => 'indicado-comissao@example.com']);
        $referred->forceFill([
            'referred_by_user_id' => $current->id,
            'referred_at' => now()->subDays(3),
        ])->save();

        $product = $this->createTestProduct(['tenant_id' => $referred->id]);
        $order = Order::create([
            'tenant_id' => $referred->id,
            'user_id' => $referred->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 50,
            'gateway' => 'stripe',
            'payment_method' => 'pix',
            'email' => 'buyer-ref-assign@test.com',
        ]);
        ReferralCommission::query()->create([
            'order_id' => $order->id,
            'referrer_user_id' => $current->id,
            'referred_user_id' => $referred->id,
            'platform_fee' => 5,
            'commission_percent' => 20,
            'amount' => 1,
            'status' => ReferralCommission::STATUS_AVAILABLE,
        ]);

        $this->actingAs($admin)
            ->put(route('plataforma.usuarios.update', $referred), [
                'name' => $referred->name,
                'email' => $referred->email,
                'referred_by_user_id' => $next->id,
                'totp_code' => $this->totpCodeForSecret($secret),
            ])
            ->assertSessionHasErrors('referred_by_user_id');

        $this->assertSame($current->id, (int) $referred->fresh()->referred_by_user_id);

        $this->actingAs($admin)
            ->put(route('plataforma.usuarios.update', $referred), [
                'name' => $referred->name,
                'email' => $referred->email,
                'referred_by_user_id' => $next->id,
                'referred_by_force' => true,
                'totp_code' => $this->totpCodeForSecret($secret),
            ])
            ->assertRedirect(route('plataforma.usuarios.show', $referred));

        $this->assertSame($next->id, (int) $referred->fresh()->referred_by_user_id);
    }
}
