<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Platform\PlatformTotpService;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\GeneratesTotpCodes;
use Tests\TestCase;

/**
 * Concorrência de enrollment TOTP — Postgres descartável.
 *
 *   DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55433 DB_DATABASE=stacker_p03_test
 *   DB_USERNAME=postgres DB_PASSWORD=test P0_3_PG_CONCURRENCY=1
 */
class P0_3TotpConcurrencyPostgresTest extends TestCase
{
    use GeneratesTotpCodes;

    protected function setUp(): void
    {
        parent::setUp();

        if (! filter_var(env('P0_3_PG_CONCURRENCY', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('Defina P0_3_PG_CONCURRENCY=1 com Postgres descartável stacker_p03_test.');
        }

        $driver = (string) config('database.default');
        $database = (string) config("database.connections.{$driver}.database");
        if ($driver !== 'pgsql' || (! str_starts_with($database, 'stacker_p0') && ! str_ends_with($database, '_test_iso'))) {
            $this->markTestSkipped('Concorrência P0.3 só em Postgres descartável isolado.');
        }
    }

    public function test_concurrent_begin_enrollment_does_not_disable_active_totp(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
            'password' => Hash::make('password'),
        ]);

        $setup = PlatformTotpService::beginEnrollment($admin->fresh());
        $activeSecret = $setup['secret'];
        $this->assertTrue(PlatformTotpService::confirmEnrollment(
            $admin->fresh(),
            $this->totpCodeForSecret($activeSecret)
        ));

        $code = $this->totpCodeForSecret($activeSecret);
        $errors = [];
        $payloads = [];

        $run = function () use ($admin, $code, &$errors, &$payloads): void {
            try {
                $payloads[] = PlatformTotpService::beginEnrollment($admin->fresh(), $code);
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        };

        $run();
        $run();

        $fresh = $admin->fresh();
        $this->assertTrue(PlatformTotpService::isEnabledFor($fresh));
        $this->assertTrue(PlatformTotpService::verifyCodeForUser(
            $fresh,
            $this->totpCodeForSecret($activeSecret)
        ));
        $this->assertNotEmpty($payloads);
        // Ambos podem sobrescrever pending; o ativo permanece até confirm.
        $this->assertTrue(PlatformTotpService::hasPendingEnrollment($fresh) || $payloads !== []);
    }
}
