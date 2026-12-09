<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Revoga sessões/remember/tokens de reset após mudança de credenciais.
 */
final class CredentialSessionRevoker
{
    /**
     * @param  string|null  $plainPassword  senha nova em claro (para logoutOtherDevices quando disponível)
     */
    public static function afterPasswordChange(User $user, Request $request, ?string $plainPassword = null, bool $keepCurrentSession = true): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();

        self::forgetPasswordResetTokens($user);

        if ($keepCurrentSession && is_string($plainPassword) && $plainPassword !== '' && Auth::check() && (int) Auth::id() === (int) $user->id) {
            try {
                Auth::logoutOtherDevices($plainPassword);
            } catch (\Throwable) {
                // driver pode não suportar; seguimos com purge manual
            }
            $request->session()->put(
                'password_hash_'.Auth::getDefaultDriver(),
                $user->getAuthPassword()
            );
            $request->session()->regenerate(true);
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
        self::purgeSessionRows($user, $keepCurrentSession ? $request->session()->getId() : null);
        if ($keepCurrentSession) {
            $request->session()->regenerate(true);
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
