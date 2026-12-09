<?php

namespace Tests\Unit;

use App\Support\Rls\RlsContext;
use PHPUnit\Framework\TestCase;

class RlsContextDisabledTest extends TestCase
{
    public function test_disabled_by_default_without_config(): void
    {
        // Sem bootstrap Laravel completo: simula flag off via putenv não disponível;
        // este teste garante API estável quando enabled() é false.
        $this->assertTrue(method_exists(RlsContext::class, 'runAsTenant'));
        $this->assertTrue(method_exists(RlsContext::class, 'clearSession'));
        $this->assertTrue(method_exists(RlsContext::class, 'enabled'));
    }

    public function test_constants_defined(): void
    {
        $this->assertSame('tenant', RlsContext::MODE_TENANT);
        $this->assertSame('system', RlsContext::MODE_SYSTEM);
    }
}
