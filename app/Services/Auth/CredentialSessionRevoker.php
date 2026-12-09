<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Revoga sessões/remember/tokens de reset após mudança de credenciais.
 * P1.1: epoch em cache + password_hash na sessão cobrem file/redis/array (além do purge DB).
 */
final class CredentialSessionRevoker
{
    public const SESSION_EPOCH_KEY = 'credential_epoch';

    public static function epochCacheKey(int|string $userId): string
    {
        return 'auth.credential_epoch.'.$userId;
    }

    public static function passwordHashSessionKey(?string $guard = null): string
    {
        return 'password_hash_'.($guard ?: Auth::getDefaultDriver());
    }

    /**
     * Marca a sessão atual como alinhada às credenciais (chamar após login bem-sucedido).
     */
    public static function stampSession(Request $request, ?Authenticatable $user = null): void
    {
        $user = $user ?? $request->user();
        if ($user === null) {
            return;
        }

        $request->session()->put(
            self::passwordHashSessionKey(),
            $user->getAuthPassword()
        );

        $epoch = Cache::get(self::epochCacheKey($user->getAuthIdentifier()));
        if ($epoch !== null) {
            $request->session()->put(self::SESSION_EPOCH_KEY, (int) $epoch);
        } else {
            $request->session()->forget(self::SESSION_EPOCH_KEY);
        }
    }

    /**
     * Invalida todas as sessões existentes (qualquer driver) até novo stamp pós-login.
     */
    public static function bumpCredentialEpoch(Authenticatable $user): int
    {
        $epoch = time();
        Cache::forever(self::epochCacheKey($user->getAuthIdentifier()), $epoch);

        return $epoch;
    }

    /**
     * True se a sessão ainda é válida para o usuário autenticado.
     */
    public static function sessionMatchesUser(Authenticatable $user, Request $request): bool
    {
        $epoch = Cache::get(self::epochCacheKey($user->getAuthIdentifier()));
        $hashKey = self::passwordHashSessionKey();
        $sessionHash = $request->session()->get($hashKey);

        if ($epoch !== null) {
            $sessionEpoch = $request->session()->get(self::SESSION_EPOCH_KEY);
            if ((int) $sessionEpoch !== (int) $epoch) {
                return false;
            }
            if (! is_string($sessionHash) || $sessionHash === '') {
                return false;
            }

            return hash_equals((string) $user->getAuthPassword(), $sessionHash);
        }

        // Sem epoch (usuário nunca teve bump): se hash existe, deve bater; se ausente, compatível (ex.: actingAs).
        if (! is_string($sessionHash) || $sessionHash === '') {
            return true;
        }

        return hash_equals((string) $user->getAuthPassword(), $sessionHash);
    }

    /**
     * @param  string|null  $plainPassword  senha nova em claro (para logoutOtherDevices quando disponível)
     */
    public static function afterPasswordChange(User $user, Request $request, ?string $plainPassword = null, bool $keepCurrentSession = true): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();

        self::forgetPasswordResetTokens($user);
        self::bumpCredentialEpoch($user);

        if ($keepCurrentSession && is_string($plainPassword) && $plainPassword !== '' && Auth::check() && (int) Auth::id() === (int) $user->id) {
            try {
                Auth::logoutOtherDevices($plainPassword);
            } catch (\Throwable) {
                // driver pode não suportar; seguimos com purge manual
            }
            self::stampSession($request, $user);
            $request->session()->regenerate(true);
            self::stampSession($request, $user);
        }

        self::purgeSessionRows($user, $keepCurrentSession ? $request->session()->getId() : null);
    }

    public static function afterPasswordReset(User $user): void
    {
        // remember_token já costuma ser rotacionado pelo ResetPasswordController
        if (! is_string($user->getRememberToken()) || $user->getRememberToken() === '') {
            $user->setRememberToken(Str::random(60));
            $user->save();
        }

        self::forgetPasswordResetTokens($user);
        self::bumpCredentialEpoch($user);
        self::purgeSessionRows($user, null);
    }

    public static function afterSensitiveIdentityChange(
        User $user,
        Request $request,
        bool $keepCurrentSession = true,
        ?string $previousEmail = null
    ): void {
        $user->setRememberToken(Str::random(60));
        $user->save();
        self::forgetPasswordResetTokens($user, $previousEmail);
        self::bumpCredentialEpoch($user);
        self::purgeSessionRows($user, $keepCurrentSession ? $request->session()->getId() : null);
        if ($keepCurrentSession) {
            $request->session()->regenerate(true);
            self::stampSession($request, $user);
        }
    }

    public static function forgetPasswordResetTokens(User $user, ?string $previousEmail = null): void
    {
        if (! Schema::hasTable('password_reset_tokens')) {
            return;
        }

        $emails = array_values(array_unique(array_filter([
            strtolower(trim((string) $user->email)),
            strtolower(trim((string) ($previousEmail ?? ''))),
            strtolower(trim((string) ($user->getOriginal('email') ?? ''))),
        ])));

        if ($emails === []) {
            return;
        }

        DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
    }

    private static function purgeSessionRows(User $user, ?string $keepSessionId): void
    {
        if (! Schema::hasTable('sessions') || ! Schema::hasColumn('sessions', 'user_id')) {
            return;
        }

        $query = DB::table('sessions')->where('user_id', $user->id);
        if (is_string($keepSessionId) && $keepSessionId !== '') {
            $query->where('id', '!=', $keepSessionId);
        }
        $query->delete();
    }
}
