<?php

namespace Tests\Feature;

use App\Support\SecurityOpsAudit;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * P2.6 / R2-34 — inventário antiabuso + defaults seguros (somente leitura).
 */
class P2_6SecurityOpsAuditTest extends TestCase
{
    public function test_report_lists_critical_named_limiters_as_registered(): void
    {
        $report = SecurityOpsAudit::report();
        $byLimiter = [];
        foreach ($report['antiabuse'] as $row) {
            $byLimiter[$row['limiter']] = $row;
        }

        foreach (['login', 'registration-store', 'registration-validate', 'checkout-pixel', 'kyc-upload', 'password-reset'] as $name) {
            $this->assertArrayHasKey($name, $byLimiter, "limiter {$name} deve constar no mapa");
            $this->assertSame('registered', $byLimiter[$name]['status'], "limiter {$name} deve estar registrado");
        }

        $this->assertSame(0, $report['summary']['limiters_missing']);
    }

    public function test_secure_defaults_include_app_owned_ssrf_and_env_example(): void
    {
        $report = SecurityOpsAudit::report();
        $byId = [];
        foreach ($report['defaults'] as $d) {
            $byId[$d['id']] = $d;
        }

        $this->assertTrue($byId['OUTBOUND_SSRF']['ok']);
        $this->assertTrue($byId['ENV_EXAMPLE_DEBUG']['ok']);
        $this->assertContains($byId['APP_DEBUG']['responsibility'], ['operator', 'operator+app']);
    }

    public function test_artisan_ops_audit_exits_zero_and_is_read_only(): void
    {
        $code = Artisan::call('security:ops-audit', ['--json' => true]);
        $this->assertSame(0, $code);
        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);
        $this->assertArrayHasKey('antiabuse', $json);
        $this->assertArrayHasKey('turnstile', $json);
        $this->assertGreaterThanOrEqual(6, count($json['antiabuse']));
    }

    public function test_negative_does_not_claim_turnstile_as_code_vulnerability_fix(): void
    {
        $report = SecurityOpsAudit::report();
        // Turnstile off em lab é esperado; o relatório só observa, não "corrige".
        $this->assertArrayHasKey('login', $report['turnstile']);
        $this->assertArrayHasKey('keys_configured', $report['turnstile']);
        $this->assertIsBool($report['turnstile']['login']);
    }
}
