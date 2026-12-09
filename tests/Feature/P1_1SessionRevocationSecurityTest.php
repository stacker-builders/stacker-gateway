<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\CredentialSessionRevoker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P1.1 / R3-13 — invalidação cross-driver após troca de senha (epoch + password_hash).
 * Dados 100% sintéticos; sqlite :memory:.
 */
class P1_1SessionRevocationSecurityTest extends TestCase
{
    private function createSeller(): User
    {
        $seller = User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
            'password' => Hash::make('password'),
            'kyc_status' => User::KYC_APPROVED,
            'account_status' => 'approved',
            'email' => 'p11-seller-'.Str::random(8).'@example.test',
        ]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        return $seller->fresh();
    }

    public function test_password_change_bumps_epoch_and_stamps_current_session(): void
    {
        $seller = $this->createSeller();
        $this->actingAs($seller);

        $this->put(route('profile.update-password'), [
            'current_password' => 'password',
            'password' => 'NewPassw0rd!',
            'password_confirmation' => 'NewPassw0rd!',
        ])->assertSessionHas('success');

        $fresh = $seller->fresh();
        $this->assertTrue(Hash::check('NewPassw0rd!', $fresh->password));
        $this->assertNotNull(Cache::get(CredentialSessionRevoker::epochCacheKey($fresh->id)));
        $this->assertSame(
            (int) Cache::get(CredentialSessionRevoker::epochCacheKey($fresh->id)),
            (int) session(CredentialSessionRevoker::SESSION_EPOCH_KEY)
        );
        $this->assertTrue(hash_equals(
            (string) $fresh->getAuthPassword(),
            (string) session(CredentialSessionRevoker::passwordHashSessionKey())
        ));
    }

    public function test_stale_session_without_matching_epoch_is_rejected(): void
    {
        $seller = $this->createSeller();
        CredentialSessionRevoker::bumpCredentialEpoch($seller);

        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(Session::driver());
        $request->setUserResolver(fn () => $seller);
        // Sessão paralela antiga: sem epoch / hash → deve falhar com epoch ativo
        $this->assertFalse(CredentialSessionRevoker::sessionMatchesUser($seller, $request));
    }

    public function test_stale_session_with_old_password_hash_is_rejected(): void
    {
        $seller = $this->createSeller();
        $oldHash = $seller->getAuthPassword();
        CredentialSessionRevoker::bumpCredentialEpoch($seller);
        $epoch = (int) Cache::get(CredentialSessionRevoker::epochCacheKey($seller->id));

        $seller->forceFill(['password' => Hash::make('BrandNewPass1!')])->save();
        $seller = $seller->fresh();

        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(Session::driver());
        $request->session()->put(CredentialSessionRevoker::SESSION_EPOCH_KEY, $epoch);
        $request->session()->put(CredentialSessionRevoker::passwordHashSessionKey(), $oldHash);
        $request->setUserResolver(fn () => $seller);

        $this->assertFalse(CredentialSessionRevoker::sessionMatchesUser($seller, $request));
    }

    public function test_freshly_stamped_session_matches_after_password_change(): void
    {
        $seller = $this->createSeller();
        $this->actingAs($seller);

        $this->put(route('profile.update-password'), [
            'current_password' => 'password',
            'password' => 'FreshPassw0rd!',
            'password_confirmation' => 'FreshPassw0rd!',
        ])->assertSessionHas('success');

        $fresh = $seller->fresh();
        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(Session::driver());
        $request->session()->put(
            CredentialSessionRevoker::SESSION_EPOCH_KEY,
            (int) Cache::get(CredentialSessionRevoker::epochCacheKey($fresh->id))
        );
        $request->session()->put(
            CredentialSessionRevoker::passwordHashSessionKey(),
            $fresh->getAuthPassword()
        );
        $request->setUserResolver(fn () => $fresh);

        $this->assertTrue(CredentialSessionRevoker::sessionMatchesUser($fresh, $request));
    }

    public function test_acting_as_without_epoch_remains_compatible(): void
    {
        $seller = $this->createSeller();
        $this->actingAs($seller)->get('/dashboard')->assertOk();
        $this->assertNull(Cache::get(CredentialSessionRevoker::epochCacheKey($seller->id)));
    }

    public function test_middleware_logs_out_stale_authenticated_request(): void
    {
        $seller = $this->createSeller();
        CredentialSessionRevoker::bumpCredentialEpoch($seller);

        // Sessão autenticada sem stamp pós-bump → redirect guest login
        $this->actingAs($seller)
            ->withSession([])
            ->get('/dashboard')
            ->assertRedirect(url('/login'));

        $this->assertGuest();
    }
}
