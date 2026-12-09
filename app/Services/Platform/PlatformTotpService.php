<?php

namespace App\Services\Platform;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PlatformTotpService
{
    private const PERIOD = 30;

    private const DIGITS = 6;

    private const PENDING_TTL_MINUTES = 30;

    public static function isEnabledFor(User $user): bool
    {
        return $user->totp_enabled_at !== null
            && is_string($user->totp_secret)
            && $user->totp_secret !== '';
    }

    public static function isRequiredFor(User $user): bool
    {
        return $user->canAccessPlatformPanel() && self::isEnabledFor($user);
    }

    public static function requiresLoginChallenge(User $user): bool
    {
        return self::isEnabledFor($user);
    }

    public static function hasPendingEnrollment(User $user): bool
    {
        if (! self::supportsPendingColumns()) {
            return false;
        }

        $pending = $user->totp_pending_secret;
        if (! is_string($pending) || $pending === '') {
            return false;
        }

        $started = $user->totp_pending_started_at;
        if ($started === null) {
            return true;
        }

        return $started->gt(now()->subMinutes(self::PENDING_TTL_MINUTES));
    }

    /**
     * Inicia enrollment sem desativar TOTP ativo.
     * Se já houver TOTP ativo, exige $currentCode válido.
     *
     * @return array{secret: string, otpauth_url: string}
     */
    public static function beginEnrollment(User $user, ?string $currentCode = null): array
    {
        return DB::transaction(function () use ($user, $currentCode) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (self::isEnabledFor($locked)) {
                $code = is_string($currentCode) ? $currentCode : '';
                if ($code === '' || ! self::verifyCodeForUser($locked, $code)) {
                    throw new \InvalidArgumentException('Código 2FA atual obrigatório para iniciar a substituição.');
                }
            }

            $secret = self::generateSecret();

            if (self::supportsPendingColumns()) {
                // Mantém totp_secret + totp_enabled_at intactos.
                $locked->totp_pending_secret = Crypt::encryptString($secret);
                $locked->totp_pending_started_at = now();
            } else {
                // Fallback legado (só se migration ainda não rodou): não zerar enabled se já ativo.
                if (! self::isEnabledFor($locked)) {
                    $locked->totp_secret = Crypt::encryptString($secret);
                    $locked->totp_enabled_at = null;
                } else {
                    throw new \RuntimeException('Migration totp_pending_secret necessária para substituir 2FA ativo.');
                }
            }

            $locked->save();

            return self::enrollmentPayload($locked, $secret);
        });
    }

    public static function cancelPendingEnrollment(User $user): void
    {
        if (! self::supportsPendingColumns()) {
            return;
        }

        DB::transaction(function () use ($user) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked->totp_pending_secret = null;
            $locked->totp_pending_started_at = null;
            $locked->save();
        });
    }

    public static function confirmEnrollment(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (self::supportsPendingColumns() && self::hasPendingEnrollment($locked)) {
                $pendingSecret = self::decryptPendingSecret($locked);
                if ($pendingSecret === null || ! self::codeMatchesSecret($pendingSecret, $code)) {
                    return false;
                }

                $locked->totp_secret = Crypt::encryptString($pendingSecret);
                $locked->totp_enabled_at = now();
                $locked->totp_pending_secret = null;
                $locked->totp_pending_started_at = null;
                $locked->save();

                return true;
            }

            // Enrollment inicial legado / sem pending: valida o secret atual ainda não habilitado.
            if (self::isEnabledFor($locked)) {
                return false;
            }

            if (! self::verifyCodeForUser($locked, $code, allowPending: true)) {
                return false;
            }

            $locked->totp_enabled_at = now();
            $locked->save();

            return true;
        });
    }

    public static function disable(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (! self::verifyCodeForUser($locked, $code)) {
                return false;
            }

            self::clearTotp($locked);

            return true;
        });
    }

    /**
     * Remove 2FA sem exigir o código TOTP da conta (ex.: reset administrativo).
     */
    public static function forceDisable(User $user): void
    {
        DB::transaction(function () use ($user) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            self::clearTotp($locked);
        });
    }

    private static function clearTotp(User $user): void
    {
        $user->totp_secret = null;
        $user->totp_enabled_at = null;
        if (self::supportsPendingColumns()) {
            $user->totp_pending_secret = null;
            $user->totp_pending_started_at = null;
        }
        $user->save();
    }

    public static function verifyCodeForUser(User $user, string $code, bool $allowPending = false): bool
    {
        $secret = self::decryptSecret($user);
        if ($secret === null) {
            return false;
        }

        if (! $allowPending && ! self::isEnabledFor($user)) {
            return false;
        }

        return self::codeMatchesSecret($secret, $code);
    }

    /**
     * @return array{secret: string, otpauth_url: string}
     */
    private static function enrollmentPayload(User $user, string $secret): array
    {
        $issuer = self::totpIssuerName();
        $account = (string) ($user->email ?? 'admin');
        $issuerEncoded = rawurlencode($issuer);
        $accountEncoded = rawurlencode($account);

        return [
            'secret' => $secret,
            'otpauth_url' => 'otpauth://totp/'.$issuerEncoded.':'.$accountEncoded
                .'?secret='.$secret
                .'&issuer='.$issuerEncoded
                .'&digits='.self::DIGITS
                .'&period='.self::PERIOD,
        ];
    }

    private static function totpIssuerName(): string
    {
        $name = trim((string) config('getfy.app_name', ''));
        if ($name !== '') {
            return $name;
        }

        $name = trim((string) config('app.name', ''));
        if ($name !== '') {
            return $name;
        }

        return 'Getfy';
    }

    private static function decryptSecret(User $user): ?string
    {
        $raw = $user->totp_secret;
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable) {
            Log::warning('PlatformTotpService: falha ao decriptar totp_secret', [
                'user_id' => $user->id,
            ]);

            return null;
        }
    }

    private static function decryptPendingSecret(User $user): ?string
    {
        $raw = $user->totp_pending_secret ?? null;
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function codeMatchesSecret(string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== self::DIGITS) {
            return false;
        }

        $timeSlice = (int) floor(time() / self::PERIOD);

        for ($i = -1; $i <= 1; $i++) {
            if (hash_equals(self::codeForSecret($secret, $timeSlice + $i), $code)) {
                return true;
            }
        }

        return false;
    }

    private static function supportsPendingColumns(): bool
    {
        static $supported = null;
        if ($supported !== null) {
            return $supported;
        }

        try {
            $supported = Schema::hasColumn('users', 'totp_pending_secret');
        } catch (\Throwable) {
            $supported = false;
        }

        return $supported;
    }

    private static function generateSecret(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $out = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    private static function codeForSecret(string $secret, int $timeSlice): string
    {
        $key = self::base32Decode($secret);
        $time = pack('N*', 0, $timeSlice);
        $hash = hash_hmac('sha1', $time, $key, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        );
        $otp = $truncated % (10 ** self::DIGITS);

        return str_pad((string) $otp, self::DIGITS, '0', STR_PAD_LEFT);
    }

    private static function base32Decode(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = strtoupper(preg_replace('/\s+/', '', $secret) ?? '');
        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        foreach (str_split($secret) as $char) {
            $val = strpos($alphabet, $char);
            if ($val === false) {
                continue;
            }
            $buffer = ($buffer << 5) | $val;
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }
}
