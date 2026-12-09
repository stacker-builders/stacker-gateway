<?php

namespace App\Support;

use App\Models\User;
use Normalizer;

/**
 * Normalização e unicidade de e-mail (P1.4 / R3-17 / R2-35).
 *
 * - NFC + lower/trim
 * - Unicidade trata alias `local+tag@domínio` como o mesmo `local@domínio`
 * - Gmail/Googlemail: ignora pontos no local-part e unifica domínio
 *
 * Não reescreve o e-mail armazenado — só a checagem de colisão.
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
     * Forma canônica para unicidade (não necessariamente o valor persistido).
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

    public static function isReservedForRegistration(string $email): bool
    {
        $normalized = self::normalize($email);
        if ($normalized === '') {
            return false;
        }

        $canonical = self::canonicalForUniqueness($normalized);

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

        if (! str_contains($canonical, '@')) {
            return false;
        }

        [$canonLocal, $canonDomain] = explode('@', $canonical, 2);
        $domains = [$canonDomain];
        if ($canonDomain === 'gmail.com') {
            $domains[] = 'googlemail.com';
        }

        $escapedLocal = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $canonLocal);

        // Plus-alias e variantes exatas do local canônico.
        $aliasQuery = (clone $query)->where(function ($q) use ($canonLocal, $escapedLocal, $domains): void {
            foreach ($domains as $domain) {
                $q->orWhereRaw('LOWER(email) = ?', [$canonLocal.'@'.$domain])
                    ->orWhereRaw('LOWER(email) LIKE ? ESCAPE ?', [$escapedLocal.'+%@'.$domain, '\\']);
            }
        });
        if ($aliasQuery->exists()) {
            return true;
        }

        // Gmail: pontos no local-part (sem migration / coluna canônica).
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
