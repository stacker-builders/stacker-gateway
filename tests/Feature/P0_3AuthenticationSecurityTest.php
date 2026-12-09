<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\Platform\PlatformTotpService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\GeneratesTotpCodes;
use Tests\TestCase;

/**
 * P0.3 — Autenticação / 2FA / sessões / e-mail admin / isolamento.
 * Dados 100% sintéticos; sqlite :memory: via phpunit.xml.
 */
class P0_3AuthenticationSecurityTest extends TestCase
{
    use GeneratesTotpCodes;

    private function createPlatformAdmin(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
            'password' => Hash::make('password'),
            'email' => 'p03-admin-'.Str::random(8).'@example.test',
        ], $overrides));
    }

    private function createSeller(array $overrides = []): User
    {
        $seller = User::factory()->create(array_merge([
            'role' => User::ROLE_INFOPRODUTOR,
            'password' => Hash::make('password'),
            'kyc_status' => User::KYC_APPROVED,
            'account_status' => 'approved',
            'email' => 'p03-seller-'.Str::random(8).'@example.test',
        ], $overrides));
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        return $seller->fresh();
    }

    private function enableTotp(User $user): string
    {
        $setup = PlatformTotpService::beginEnrollment($user->fresh());
        $code = $this->totpCodeForSecret($setup['secret']);
        $this->assertTrue(PlatformTotpService::confirmEnrollment($user->fresh(), $code));

        return $setup['secret'];
    }

    private function seedSessionRow(User $user, string $sessionId): void
    {
        if (! Schema::hasTable('sessions') || ! Schema::hasColumn('sessions', 'user_id')) {
            return;
        }

        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'P0.3-synthetic',
            'payload' => base64_encode('synthetic'),
            'last_activity' => time(),
        ]);
    }

    public function test_initial_totp_enrollment_and_confirm(): void
    {
        $admin = $this->createPlatformAdmin();
        $setup = PlatformTotpService::beginEnrollment($admin->fresh());
        $this->assertNotEmpty($setup['secret']);
        $this->assertFalse(PlatformTotpService::isEnabledFor($admin->fresh()));
        $this->assertTrue(PlatformTotpService::hasPendingEnrollment($admin->fresh())
            || $admin->fresh()->totp_secret !== null);

        $ok = PlatformTotpService::confirmEnrollment(
            $admin->fresh(),
            $this->totpCodeForSecret($setup['secret'])
        );
        $this->assertTrue($ok);
        $this->assertTrue(PlatformTotpService::isEnabledFor($admin->fresh()));
        $this->assertFalse(PlatformTotpService::hasPendingEnrollment($admin->fresh()));
    }

    public function test_begin_enrollment_with_active_totp_keeps_active_secret(): void
    {
        $admin = $this->createPlatformAdmin();
        $activeSecret = $this->enableTotp($admin);
        $admin = $admin->fresh();
        $enabledAt = $admin->totp_enabled_at;
        $encryptedActive = $admin->totp_secret;

        try {
            PlatformTotpService::beginEnrollment($admin->fresh(), null);
            $this->fail('beginEnrollment sem código atual deveria falhar com TOTP ativo.');
        } catch (\InvalidArgumentException) {
            // esperado
        }

        // Novo enrollment com código atual válido.
        $pending = PlatformTotpService::beginEnrollment(
            $admin->fresh(),
            $this->totpCodeForSecret($activeSecret)
        );
        $fresh = $admin->fresh();
        $this->assertTrue(PlatformTotpService::isEnabledFor($fresh));
        $this->assertSame($encryptedActive, $fresh->totp_secret);
        $this->assertEquals($enabledAt?->timestamp, $fresh->totp_enabled_at?->timestamp);
        $this->assertNotSame($activeSecret, $pending['secret']);
        $this->assertTrue(PlatformTotpService::hasPendingEnrollment($fresh));
        // Código antigo ainda valida o ativo.
        $this->assertTrue(PlatformTotpService::verifyCodeForUser(
            $fresh,
            $this->totpCodeForSecret($activeSecret)
        ));
    }

    public function test_cancel_pending_enrollment_preserves_active_totp(): void
    {
        $admin = $this->createPlatformAdmin();
        $activeSecret = $this->enableTotp($admin);
        PlatformTotpService::beginEnrollment(
            $admin->fresh(),
            $this->totpCodeForSecret($activeSecret)
        );
        $this->assertTrue(PlatformTotpService::hasPendingEnrollment($admin->fresh()));

        PlatformTotpService::cancelPendingEnrollment($admin->fresh());
        $fresh = $admin->fresh();
        $this->assertFalse(PlatformTotpService::hasPendingEnrollment($fresh));
        $this->assertTrue(PlatformTotpService::isEnabledFor($fresh));
        $this->assertTrue(PlatformTotpService::verifyCodeForUser(
            $fresh,
            $this->totpCodeForSecret($activeSecret)
        ));
    }

    public function test_confirm_rejects_invalid_code_and_keeps_active(): void
    {
        $admin = $this->createPlatformAdmin();
        $activeSecret = $this->enableTotp($admin);
        PlatformTotpService::beginEnrollment(
            $admin->fresh(),
            $this->totpCodeForSecret($activeSecret)
        );

        $this->assertFalse(PlatformTotpService::confirmEnrollment($admin->fresh(), '000000'));
        $fresh = $admin->fresh();
        $this->assertTrue(PlatformTotpService::isEnabledFor($fresh));
        $this->assertTrue(PlatformTotpService::hasPendingEnrollment($fresh));
    }

    public function test_legitimate_totp_replacement_swaps_only_after_confirm(): void
    {
        $admin = $this->createPlatformAdmin();
        $activeSecret = $this->enableTotp($admin);
        $pending = PlatformTotpService::beginEnrollment(
            $admin->fresh(),
            $this->totpCodeForSecret($activeSecret)
        );

        $this->assertTrue(PlatformTotpService::confirmEnrollment(
            $admin->fresh(),
            $this->totpCodeForSecret($pending['secret'])
        ));
        $fresh = $admin->fresh();
        $this->assertTrue(PlatformTotpService::isEnabledFor($fresh));
        $this->assertFalse(PlatformTotpService::hasPendingEnrollment($fresh));
        $this->assertFalse(PlatformTotpService::verifyCodeForUser(
            $fresh,
            $this->totpCodeForSecret($activeSecret)
        ));
        $this->assertTrue(PlatformTotpService::verifyCodeForUser(
            $fresh,
            $this->totpCodeForSecret($pending['secret'])
        ));
    }

    public function test_disable_totp_requires_password_and_code(): void
    {
        $admin = $this->createPlatformAdmin();
        $secret = $this->enableTotp($admin);

        $this->actingAs($admin)->post(route('plataforma.security.totp.disable'), [
            'totp_code' => $this->totpCodeForSecret($secret),
        ])->assertSessionHasErrors('current_password');
        $this->assertTrue(PlatformTotpService::isEnabledFor($admin->fresh()));

        $this->actingAs($admin)->post(route('plataforma.security.totp.disable'), [
            'totp_code' => $this->totpCodeForSecret($secret),
            'current_password' => 'wrong-password',
        ])->assertSessionHas('error');
        $this->assertTrue(PlatformTotpService::isEnabledFor($admin->fresh()));

        $this->actingAs($admin)->post(route('plataforma.security.totp.disable'), [
            'totp_code' => $this->totpCodeForSecret($secret),
            'current_password' => 'password',
        ])->assertSessionHas('success');
        $this->assertFalse(PlatformTotpService::isEnabledFor($admin->fresh()));
    }

    public function test_begin_http_requires_password_and_current_totp_when_active(): void
    {
        $seller = $this->createSeller();
        $secret = $this->enableTotp($seller);

        $this->actingAs($seller)->postJson(route('security.totp.begin'), [])
            ->assertStatus(422);

        $this->actingAs($seller)->postJson(route('security.totp.begin'), [
            'current_password' => 'password',
        ])->assertStatus(422);

        $ok = $this->actingAs($seller)->postJson(route('security.totp.begin'), [
            'current_password' => 'password',
            'totp_code' => $this->totpCodeForSecret($secret),
        ]);
        $ok->assertOk();
        $ok->assertJsonStructure(['secret', 'otpauth_url', 'replacing_active']);
        $this->assertTrue($ok->json('replacing_active'));
        $this->assertTrue(PlatformTotpService::isEnabledFor($seller->fresh()));
    }

    public function test_user_model_hides_totp_secrets_from_serialization(): void
    {
        $admin = $this->createPlatformAdmin();
        $secret = $this->enableTotp($admin);
        PlatformTotpService::beginEnrollment(
            $admin->fresh(),
            $this->totpCodeForSecret($secret)
        );
        $arr = $admin->fresh()->toArray();
        $this->assertArrayNotHasKey('totp_secret', $arr);
        $this->assertArrayNotHasKey('totp_pending_secret', $arr);
        $this->assertArrayNotHasKey('password', $arr);
    }

    public function test_platform_email_change_requires_password_and_revokes_sessions(): void
    {
        $admin = $this->createPlatformAdmin(['email' => 'p03-old@example.test']);
        $rememberBefore = $admin->getRememberToken() ?: 'seed';
        $admin->forceFill(['remember_token' => $rememberBefore])->save();
        $this->seedSessionRow($admin, 'sess-other-email');

        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => 'p03-old@example.test'],
                ['token' => Hash::make('token'), 'created_at' => now()]
            );
        }

        $this->actingAs($admin)->post(route('plataforma.profile.update'), [
            'name' => $admin->name,
            'email' => 'p03-new@example.test',
        ])->assertSessionHasErrors('current_password');
        $this->assertSame('p03-old@example.test', $admin->fresh()->email);

        $this->actingAs($admin)->post(route('plataforma.profile.update'), [
            'name' => $admin->name,
            'email' => 'p03-new@example.test',
            'current_password' => 'password',
        ])->assertSessionHas('success');

        $fresh = $admin->fresh();
        $this->assertSame('p03-new@example.test', $fresh->email);
        $this->assertNotSame($rememberBefore, $fresh->getRememberToken());

        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
            $this->assertSame(
                0,
                (int) DB::table('sessions')->where('user_id', $admin->id)->where('id', 'sess-other-email')->count()
            );
        }
        if (Schema::hasTable('password_reset_tokens')) {
            $this->assertSame(
                0,
                (int) DB::table('password_reset_tokens')->where('email', 'p03-old@example.test')->count()
            );
        }
    }

    public function test_platform_email_change_with_totp_requires_code(): void
    {
        $admin = $this->createPlatformAdmin(['email' => 'p03-totp-mail@example.test']);
        $secret = $this->enableTotp($admin);

        $this->actingAs($admin->fresh())->post(route('plataforma.profile.update'), [
            'name' => $admin->name,
            'email' => 'p03-totp-mail-2@example.test',
            'current_password' => 'password',
        ])->assertSessionHasErrors('totp_code');
        $this->assertSame('p03-totp-mail@example.test', $admin->fresh()->email);

        $this->actingAs($admin->fresh())->post(route('plataforma.profile.update'), [
            'name' => $admin->name,
            'email' => 'p03-totp-mail-2@example.test',
            'current_password' => 'password',
            'totp_code' => $this->totpCodeForSecret($secret),
        ])->assertSessionHas('success');
        $this->assertSame('p03-totp-mail-2@example.test', $admin->fresh()->email);
    }

    public function test_password_change_revokes_other_sessions_and_remember_token(): void
    {
        $seller = $this->createSeller();
        $oldRemember = 'remember-old-'.Str::random(8);
        $seller->forceFill(['remember_token' => $oldRemember])->save();
        $this->seedSessionRow($seller, 'sess-other-pwd');

        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => strtolower($seller->email)],
                ['token' => Hash::make('reset'), 'created_at' => now()]
            );
        }

        $this->actingAs($seller)->put(route('profile.update-password'), [
            'current_password' => 'password',
            'password' => 'NewPassw0rd!',
            'password_confirmation' => 'NewPassw0rd!',
        ])->assertSessionHas('success');

        $fresh = $seller->fresh();
        $this->assertTrue(Hash::check('NewPassw0rd!', $fresh->password));
        $this->assertNotSame($oldRemember, $fresh->getRememberToken());

        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
            $this->assertSame(
                0,
                (int) DB::table('sessions')->where('user_id', $seller->id)->where('id', 'sess-other-pwd')->count()
            );
        }
        if (Schema::hasTable('password_reset_tokens')) {
            $this->assertSame(
                0,
                (int) DB::table('password_reset_tokens')->where('email', strtolower($seller->email))->count()
            );
        }
    }

    public function test_password_reset_purges_all_sessions(): void
    {
        $seller = $this->createSeller();
        $this->seedSessionRow($seller, 'sess-reset-a');
        $this->seedSessionRow($seller, 'sess-reset-b');

        $token = Password::broker()->createToken($seller);
        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $seller->email,
            'password' => 'ResetPassw0rd!',
            'password_confirmation' => 'ResetPassw0rd!',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('ResetPassw0rd!', $seller->fresh()->password));
        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
            $this->assertSame(0, (int) DB::table('sessions')->where('user_id', $seller->id)->count());
        }
    }

    public function test_member_area_forgot_password_blocks_platform_admin(): void
    {
        $admin = $this->createPlatformAdmin(['email' => 'p03-admin-member@example.test']);
        $seller = $this->createSeller();
        $checkoutSlug = 'm'.Str::lower(Str::random(8));
        $product = $this->createTestProduct([
            'tenant_id' => $seller->id,
            'type' => Product::TYPE_AREA_MEMBROS,
            'checkout_slug' => $checkoutSlug,
            'slug' => $checkoutSlug,
        ]);

        // Status genérico (não revela existência); não deve criar token para admin.
        $before = Schema::hasTable('password_reset_tokens')
            ? (int) DB::table('password_reset_tokens')->where('email', strtolower($admin->email))->count()
            : 0;

        $this->post(route('member-area.password.email', ['slug' => $checkoutSlug]), [
            'email' => $admin->email,
        ])->assertSessionHas('status');

        if (Schema::hasTable('password_reset_tokens')) {
            $after = (int) DB::table('password_reset_tokens')->where('email', strtolower($admin->email))->count();
            $this->assertSame($before, $after);
        }
    }

    public function test_seller_cannot_access_platform_profile_email_change(): void
    {
        $seller = $this->createSeller();
        $this->actingAs($seller)->post(route('plataforma.profile.update'), [
            'name' => 'Hack',
            'email' => 'p03-escalation@example.test',
            'current_password' => 'password',
        ])->assertForbidden();
    }

    public function test_aluno_cannot_use_seller_totp_routes(): void
    {
        $member = User::factory()->create([
            'role' => User::ROLE_ALUNO,
            'tenant_id' => null,
            'password' => Hash::make('password'),
            'email' => 'p03-aluno-'.Str::random(6).'@example.test',
        ]);

        $this->assertFalse($member->canAccessSellerPanel());
        $this->assertFalse($member->canAccessPlatformPanel());

        $this->actingAs($member)->postJson(route('security.totp.begin'), [
            'current_password' => 'password',
        ])->assertForbidden();
    }

    public function test_login_flows_still_work_without_totp(): void
    {
        $seller = $this->createSeller();
        $this->post('/login', [
            'email' => $seller->email,
            'password' => 'password',
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($seller);

        $this->post('/logout');

        $admin = $this->createPlatformAdmin();
        $this->post('/plataforma/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('plataforma.dashboard'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_recovery_codes_feature_absent_documented_as_residual(): void
    {
        // Produto não implementa recovery codes — garantir que não há bypass inventado.
        $this->assertFalse(
            method_exists(PlatformTotpService::class, 'consumeRecoveryCode'),
            'Não introduzir recovery codes ad hoc nesta fase.'
        );
        $this->assertTrue(true);
    }
}
