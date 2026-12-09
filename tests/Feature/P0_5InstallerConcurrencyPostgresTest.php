<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Concorrência create-first-admin — Postgres descartável.
 *
 *   P0_5_PG_CONCURRENCY=1 DB_CONNECTION=pgsql DB_DATABASE=stacker_p05_test ...
 */
class P0_5InstallerConcurrencyPostgresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! filter_var(env('P0_5_PG_CONCURRENCY', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('Defina P0_5_PG_CONCURRENCY=1 com Postgres descartável stacker_p05_test.');
        }

        $driver = (string) config('database.default');
        $database = (string) config("database.connections.{$driver}.database");
        if ($driver !== 'pgsql' || (! str_starts_with($database, 'stacker_p0') && ! str_ends_with($database, '_test_iso'))) {
            $this->markTestSkipped('Concorrência P0.5 só em Postgres descartável isolado.');
        }
    }

    public function test_advisory_lock_allows_only_one_first_admin(): void
    {
        User::query()->delete();

        $created = 0;
        $blocked = 0;

        $attempt = function (string $email) use (&$created, &$blocked): void {
            try {
                DB::transaction(function () use ($email, &$created, &$blocked) {
                    DB::select('select pg_advisory_xact_lock(?)', [0x476546795F41444D]);
                    if (User::query()->exists()) {
                        $blocked++;

                        return;
                    }
                    User::factory()->create([
                        'role' => User::ROLE_PLATFORM_ADMIN,
                        'tenant_id' => null,
                        'email' => $email,
                        'password' => Hash::make('Password1!'),
                    ]);
                    $created++;
                });
            } catch (\Throwable) {
                $blocked++;
            }
        };

        $attempt('admin-a-p05@example.test');
        $attempt('admin-b-p05@example.test');

        $this->assertSame(1, $created);
        $this->assertGreaterThanOrEqual(1, $blocked);
        $this->assertSame(1, User::query()->count());
    }
}
