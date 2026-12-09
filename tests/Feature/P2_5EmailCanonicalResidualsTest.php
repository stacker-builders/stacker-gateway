<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\NormalizedEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Residuais P2.5 — titular canônico ≠ privilégio; conflitos; bypass Eloquent.
 */
class P2_5EmailCanonicalResidualsTest extends TestCase
{
    public function test_smallest_id_canonical_holder_does_not_impersonate_conflict_account(): void
    {
        $holder = User::query()->create([
            'name' => 'Holder',
            'email' => 'owner@example.com',
            'password' => Hash::make('holder-secret'),
            'role' => User::ROLE_INFOPRODUTOR,
        ]);
        $conflict = User::query()->create([
            'name' => 'Conflict',
            'email' => 'conflict-temp-'.uniqid('', true).'@example.com',
            'password' => Hash::make('conflict-secret'),
            'role' => User::ROLE_CLIENTE,
        ]);
        $conflict->forceFill([
            'email' => 'owner+legacy@example.com',
            'email_canonical' => null,
            'email_canonical_conflict' => true,
        ])->save();

        $holder->refresh();
        $conflict->refresh();

        $this->assertSame($holder->id, User::query()->where('email_canonical', 'owner@example.com')->orderBy('id')->value('id'));
        $this->assertNotSame($holder->email, $conflict->email);
        $this->assertTrue((bool) $conflict->email_canonical_conflict);

        // Autenticação continua por e-mail de login distinto — sem transferência de senha/sessão.
        $this->assertTrue(Hash::check('holder-secret', $holder->password));
        $this->assertFalse(Hash::check('holder-secret', $conflict->password));
        $this->assertTrue(Hash::check('conflict-secret', $conflict->password));
    }

    public function test_conflict_null_canonical_still_blocks_alias_registration_via_is_taken(): void
    {
        $holder = User::query()->create([
            'name' => 'H',
            'email' => 'uniq-res@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
        ]);
        $orphan = User::query()->create([
            'name' => 'O',
            'email' => 'orphan-'.uniqid('', true).'@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_CLIENTE,
        ]);
        $orphan->forceFill([
            'email' => 'uniq-res+dup@example.com',
            'email_canonical' => null,
            'email_canonical_conflict' => true,
        ])->save();

        $this->assertNull($orphan->fresh()->email_canonical);
        // Orphan com canônico NULL + conflict ainda bloqueia aliases (não contorna unicidade).
        $this->assertTrue(NormalizedEmail::isTaken('uniq-res+new@example.com'));
        $this->assertTrue(NormalizedEmail::isTaken('uniq-res@example.com', $holder->id));
        $this->assertTrue(NormalizedEmail::isTaken('uniq-res+brandnew@example.com', $orphan->id));
    }

    public function test_db_table_bypass_leaves_canonical_inconsistent_until_sync(): void
    {
        if (! Schema::hasColumn('users', 'email_canonical')) {
            $this->markTestSkipped('coluna email_canonical ausente');
        }

        $user = User::query()->create([
            'name' => 'Bypass',
            'email' => 'bypass-orig-'.uniqid('', true).'@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
        ]);

        $newEmail = 'bypass-new-'.uniqid('', true).'@example.com';
        DB::table('users')->where('id', $user->id)->update(['email' => $newEmail]);

        $user->refresh();
        $this->assertSame($newEmail, $user->email);
        $this->assertNotSame(
            NormalizedEmail::canonicalForUniqueness($newEmail),
            $user->email_canonical,
            'bypass Eloquent deixa canônico desatualizado'
        );

        NormalizedEmail::syncCanonicalAttributes($user);
        $user->saveQuietly();
        $user->refresh();
        $this->assertSame(
            NormalizedEmail::canonicalForUniqueness($newEmail),
            $user->email_canonical
        );
    }

    public function test_diagnose_command_lists_conflicts(): void
    {
        User::query()->create([
            'name' => 'Keep',
            'email' => 'diag-keep@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
        ]);
        $c = User::query()->create([
            'name' => 'Conflict',
            'email' => 'diag-c-'.uniqid('', true).'@example.com',
            'password' => Hash::make('password'),
            'role' => User::ROLE_CLIENTE,
        ]);
        $c->forceFill([
            'email' => 'diag-keep+x@example.com',
            'email_canonical' => null,
            'email_canonical_conflict' => true,
        ])->save();

        $code = \Illuminate\Support\Facades\Artisan::call('email-canonical:diagnose', ['--json' => true]);
        $this->assertSame(0, $code);
        $json = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $this->assertIsArray($json);
        $this->assertGreaterThanOrEqual(1, (int) ($json['collision_groups'] ?? 0));
        $this->assertGreaterThanOrEqual(1, (int) ($json['groups'][0]['conflict_flags'] ?? 0));
    }
}
