<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\NormalizedEmail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P2.5 — coluna email_canonical + unicidade (SQLite/phpunit default).
 */
class P2_5EmailCanonicalUniquenessTest extends TestCase
{
    public function test_migration_columns_exist_after_refresh(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'email_canonical'));
        $this->assertTrue(Schema::hasColumn('users', 'email_canonical_conflict'));
    }

    public function test_creating_user_persists_canonical_without_rewriting_login_email(): void
    {
        $user = User::query()->create([
            'name' => 'Canon',
            'email' => 'John.Doe+Promo@Gmail.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
        ]);

        // setEmailAttribute lower/trim — não remove + nem dots do login.
        $this->assertSame('john.doe+promo@gmail.com', $user->email);
        $this->assertSame('johndoe@gmail.com', $user->email_canonical);
        $this->assertFalse((bool) $user->email_canonical_conflict);
    }

    public function test_alias_and_gmail_dot_variants_blocked_by_is_taken_and_unique(): void
    {
        User::query()->create([
            'name' => 'Owner',
            'email' => 'seller@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
            'tenant_id' => 1,
        ]);

        $this->assertTrue(NormalizedEmail::isTaken('seller+tag@example.com'));

        $this->expectException(QueryException::class);
        User::query()->create([
            'name' => 'Alias',
            'email' => 'seller+other@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
            'tenant_id' => 2,
        ]);
    }

    public function test_backfill_marks_collision_without_merge_or_email_rewrite(): void
    {
        // Simula duas contas já existentes com mesmo canônico (antes do unique).
        $a = User::query()->create([
            'name' => 'A',
            'email' => 'user@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
        ]);
        // Força segundo insert contornando unique via update posterior (estado legado).
        $b = User::query()->create([
            'name' => 'B',
            'email' => 'user-temp-'.uniqid('', true).'@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_CLIENTE,
        ]);

        // Marca colisão como o backfill faria: menor id mantém, outro conflict.
        $b->forceFill([
            'email' => 'user+dup@example.com',
            'email_canonical' => null,
            'email_canonical_conflict' => true,
        ]);
        // saving sync pode tentar reassinar — e-mail dirty + holder existe → conflict.
        $b->save();

        $a->refresh();
        $b->refresh();

        $this->assertSame('user@example.com', $a->email);
        $this->assertSame('user@example.com', $a->email_canonical);
        $this->assertSame('user+dup@example.com', $b->email);
        $this->assertTrue((bool) $b->email_canonical_conflict);
        $this->assertNull($b->email_canonical);
        $this->assertTrue(NormalizedEmail::isTaken('user+x@example.com'));
        $this->assertSame(2, User::query()->count());
    }

    public function test_fingerprint_and_mask_do_not_leak_full_email(): void
    {
        $fp = NormalizedEmail::fingerprint('secret.user@example.com');
        $mask = NormalizedEmail::maskForDisplay('secret.user@example.com');
        $this->assertSame(12, strlen($fp));
        $this->assertStringNotContainsString('secret.user', $mask);
        $this->assertStringNotContainsString('secret.user@example.com', $fp);
    }

    public function test_corporate_domain_does_not_strip_dots(): void
    {
        $this->assertSame(
            'john.doe@corp.example',
            NormalizedEmail::canonicalForUniqueness('john.doe+tag@corp.example')
        );
        $this->assertNotSame(
            NormalizedEmail::canonicalForUniqueness('johndoe@corp.example'),
            NormalizedEmail::canonicalForUniqueness('john.doe@corp.example')
        );
    }
}
