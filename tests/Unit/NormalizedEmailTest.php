<?php

namespace Tests\Unit;

use App\Models\User;
use App\Support\NormalizedEmail;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * P1.4 / R3-17 / R2-35 — normalização NFC, alias + e unicidade.
 */
class NormalizedEmailTest extends TestCase
{
    public function test_normalize_applies_lower_trim_and_nfc(): void
    {
        $this->assertSame('user@example.com', NormalizedEmail::normalize('  User@Example.COM  '));

        // Café em NFD → NFC (se ext-intl disponível)
        $nfd = "cafe\u{0301}@example.com";
        $normalized = NormalizedEmail::normalize($nfd);
        $this->assertSame(strtolower($normalized), $normalized);
        $this->assertStringContainsString('@example.com', $normalized);
    }

    public function test_canonical_strips_plus_alias_and_gmail_dots(): void
    {
        $this->assertSame(
            'user@example.com',
            NormalizedEmail::canonicalForUniqueness('user+promo@example.com')
        );
        $this->assertSame(
            'johndoe@gmail.com',
            NormalizedEmail::canonicalForUniqueness('john.doe+news@googlemail.com')
        );
    }

    public function test_is_taken_detects_plus_alias_collision(): void
    {
        User::query()->create([
            'name' => 'Owner',
            'email' => 'seller@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
            'tenant_id' => 1,
        ]);

        $this->assertTrue(NormalizedEmail::isTaken('seller+tag@example.com'));
        $this->assertFalse(NormalizedEmail::isTaken('other@example.com'));
    }

    public function test_is_taken_detects_gmail_dot_collision(): void
    {
        User::query()->create([
            'name' => 'Gmail',
            'email' => 'john.doe@gmail.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
            'tenant_id' => 2,
        ]);

        $this->assertTrue(NormalizedEmail::isTaken('johndoe@gmail.com'));
        $this->assertTrue(NormalizedEmail::isTaken('john.doe+x@googlemail.com'));
    }
}
