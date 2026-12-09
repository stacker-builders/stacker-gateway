<?php

namespace Tests\Feature;

use App\Support\NormalizedEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P2.5 — concorrência / unique em PostgreSQL descartável (`stacker_p0*`).
 * Ativa com: P25_PG_CONCURRENCY=1 (+ DB_*).
 */
class P2_5EmailCanonicalPostgresConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (env('P25_PG_CONCURRENCY') !== '1') {
            $this->markTestSkipped('P25_PG_CONCURRENCY!=1 — teste PG isolado desligado.');
        }

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Driver não é pgsql.');
        }

        $this->assertTrue(Schema::hasColumn('users', 'email_canonical'));
    }

    public function test_unique_rejects_second_row_with_same_canonical(): void
    {
        $emailA = 'race.user+a@example.com';
        $emailB = 'race.user+b@example.com';
        $canonical = NormalizedEmail::canonicalForUniqueness($emailA);
        $this->assertSame($canonical, NormalizedEmail::canonicalForUniqueness($emailB));

        $password = Hash::make('password');
        $now = now();

        DB::statement('SAVEPOINT p25_email_canonical_race');

        DB::table('users')->insert([
            'name' => 'Race1',
            'email' => strtolower($emailA),
            'email_canonical' => $canonical,
            'email_canonical_conflict' => false,
            'password' => $password,
            'role' => 'infoprodutor',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $secondOk = true;
        DB::statement('SAVEPOINT p25_email_canonical_race2');
        try {
            DB::table('users')->insert([
                'name' => 'Race2',
                'email' => strtolower($emailB),
                'email_canonical' => $canonical,
                'email_canonical_conflict' => false,
                'password' => $password,
                'role' => 'infoprodutor',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable) {
            $secondOk = false;
            DB::statement('ROLLBACK TO SAVEPOINT p25_email_canonical_race2');
        }

        $this->assertFalse($secondOk, 'Segundo insert com mesmo canônico deveria falhar na unique');
        $this->assertSame(
            1,
            (int) DB::table('users')->where('email_canonical', $canonical)->count()
        );

        DB::statement('RELEASE SAVEPOINT p25_email_canonical_race');
    }

    public function test_unique_index_exists_in_pg(): void
    {
        $row = DB::selectOne(
            "SELECT 1 AS ok FROM pg_indexes WHERE indexname = 'users_email_canonical_unique'"
        );
        $this->assertNotNull($row);
    }
}
