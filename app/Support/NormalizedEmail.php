<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Normalizer;

/**
 * Normalização e unicidade de e-mail (P1.4 / R3-17 / R2-35 + P2.5 coluna canônica).
 *
 * - NFC + lower/trim
 * - Unicidade trata alias `local+tag@domínio` como o mesmo `local@domínio`
 * - Gmail/Googlemail: ignora pontos no local-part e unifica domínio
 *
 * Não reescreve o e-mail armazenado usado para login/comunicação — só a chave canônica.
 */
class NormalizedEmail
{
    /** @var list<string> */
    private const GMAIL_DOMAINS = ['gmail.com', 'googlemail.com'];

    public static function normalize(?string $email): string
    {
        $email = strtolower(trim((string) $email));
        if ($email === '') {
            return '';
        }

        if (class_exists(Normalizer::class)) {
            $nfc = Normalizer::normalize($email, Normalizer::FORM_C);
            if (is_string($nfc) && $nfc !== '') {
                $email = strtolower(trim($nfc));
            }
        }

        return $email;
    }

    /**
     * Forma canônica para unicidade (não necessariamente o valor de login).
     */
    public static function canonicalForUniqueness(?string $email): string
    {
        $email = self::normalize($email);
        if ($email === '' || ! str_contains($email, '@')) {
            return $email;
        }

        [$local, $domain] = explode('@', $email, 2);
        $local = explode('+', $local, 2)[0];

        if (in_array($domain, self::GMAIL_DOMAINS, true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return $local.'@'.$domain;
    }

    /**
     * Fingerprint seguro para logs (sem e-mail completo).
     */
    public static function fingerprint(?string $email): string
    {
        $normalized = self::normalize($email);
        if ($normalized === '') {
            return 'empty';
        }

        return substr(hash('sha256', $normalized), 0, 12);
    }

    public static function maskForDisplay(?string $email): string
    {
        $email = self::normalize($email);
        if ($email === '' || ! str_contains($email, '@')) {
            return '***';
        }

        [$local, $domain] = explode('@', $email, 2);
        $localMask = strlen($local) <= 1 ? '*' : substr($local, 0, 1).str_repeat('*', min(6, strlen($local) - 1));
        $domainParts = explode('.', $domain);
        $domainMask = implode('.', array_map(
            static fn (string $part): string => $part === '' ? '' : substr($part, 0, 1).'***',
            $domainParts
        ));

        return $localMask.'@'.$domainMask;
    }

    /**
     * Mantém email_canonical / conflict alinhados ao e-mail (sem alterar o e-mail de login).
     */
    /**
     * Recupera canônico após bypass de Query Builder (não substitui o evento Eloquent).
     * Fail-safe: não faz merge; marca conflict se o canônico já tiver holder.
     */
    public static function syncCanonicalForUserId(int $userId): bool
    {
        if ($userId <= 0 || ! Schema::hasColumn('users', 'email_canonical')) {
            return false;
        }

        $user = User::query()->find($userId);
        if (! $user) {
            return false;
        }

        self::syncCanonicalAttributes($user);
        $user->saveQuietly();

        return true;
    }

    public static function syncCanonicalAttributes(User $user): void
    {
        if (! Schema::hasColumn('users', 'email_canonical')) {
            return;
        }

        $canonical = self::canonicalForUniqueness($user->email);
        if ($canonical === '') {
            $user->setAttribute('email_canonical', null);
            $user->setAttribute('email_canonical_conflict', false);

            return;
        }

        // Conta em revisão: só tenta reassumir canônico se o e-mail mudou.
        if ((bool) ($user->email_canonical_conflict ?? false) && ! $user->isDirty('email')) {
            return;
        }

        $holderId = User::query()
            ->when($user->exists, static fn ($q) => $q->where('id', '!=', $user->id))
            ->where('email_canonical', $canonical)
            ->orderBy('id')
            ->value('id');

        if ($holderId !== null) {
            // Deixa a unique do banco rejeitar creates; updates com conflito ficam em revisão.
            if ($user->exists) {
                $user->setAttribute('email_canonical', null);
                $user->setAttribute('email_canonical_conflict', true);
            } else {
                $user->setAttribute('email_canonical', $canonical);
                $user->setAttribute('email_canonical_conflict', false);
            }

            return;
        }

        $user->setAttribute('email_canonical', $canonical);
        $user->setAttribute('email_canonical_conflict', false);
    }

    public static function isReservedForRegistration(string $email): bool
    {
        $normalized = self::normalize($email);
        if ($normalized === '') {
            return false;
        }

        $canonical = self::canonicalForUniqueness($normalized);

        if (Schema::hasColumn('users', 'email_canonical') && $canonical !== '') {
            $byCanonical = User::query()
                ->where('role', User::ROLE_PLATFORM_ADMIN)
                ->where('email_canonical', $canonical)
                ->exists();
            if ($byCanonical) {
                return true;
            }
        }

        return User::query()
            ->where('role', User::ROLE_PLATFORM_ADMIN)
            ->get(['email'])
            ->contains(function (User $user) use ($normalized, $canonical): bool {
                $existing = self::normalize($user->email);

                return $existing === $normalized
                    || self::canonicalForUniqueness($existing) === $canonical;
            });
    }

    public static function isTaken(string $email, ?int $ignoreUserId = null): bool
    {
        $normalized = self::normalize($email);
        if ($normalized === '') {
            return false;
        }

        $canonical = self::canonicalForUniqueness($normalized);

        $query = User::query();
        if ($ignoreUserId !== null) {
            $query->where('id', '!=', $ignoreUserId);
        }

        if ((clone $query)->whereRaw('LOWER(email) = ?', [$normalized])->exists()) {
            return true;
        }

        if (Schema::hasColumn('users', 'email_canonical') && $canonical !== '') {
            if ((clone $query)->where('email_canonical', $canonical)->exists()) {
                return true;
            }

            // Contas em conflito (canônico NULL) — varrer conjunto pequeno.
            $orphans = (clone $query)
                ->where(function ($q): void {
                    $q->where('email_canonical_conflict', true)
                        ->orWhereNull('email_canonical');
                })
                ->limit(5000)
                ->pluck('email');

            foreach ($orphans as $existing) {
                if (self::canonicalForUniqueness((string) $existing) === $canonical) {
                    return true;
                }
            }

            return false;
        }

        if (! str_contains($canonical, '@')) {
            return false;
        }

        [$canonLocal, $canonDomain] = explode('@', $canonical, 2);
        $domains = [$canonDomain];
        if ($canonDomain === 'gmail.com') {
            $domains[] = 'googlemail.com';
        }

        $escapedLocal = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $canonLocal);

        $aliasQuery = (clone $query)->where(function ($q) use ($canonLocal, $escapedLocal, $domains): void {
            foreach ($domains as $domain) {
                $q->orWhereRaw('LOWER(email) = ?', [$canonLocal.'@'.$domain])
                    ->orWhereRaw('LOWER(email) LIKE ? ESCAPE ?', [$escapedLocal.'+%@'.$domain, '\\']);
            }
        });
        if ($aliasQuery->exists()) {
            return true;
        }

        if ($canonDomain === 'gmail.com') {
            $gmailEmails = (clone $query)
                ->where(function ($q): void {
                    $q->whereRaw("LOWER(email) LIKE '%@gmail.com'")
                        ->orWhereRaw("LOWER(email) LIKE '%@googlemail.com'");
                })
                ->limit(2000)
                ->pluck('email');

            foreach ($gmailEmails as $existing) {
                if (self::canonicalForUniqueness((string) $existing) === $canonical) {
                    return true;
                }
            }
        }

        return false;
    }
}
