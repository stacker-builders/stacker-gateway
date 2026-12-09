<?php

namespace Tests\Unit;

use App\Support\Rls\TenantOwnershipGuard;
use PHPUnit\Framework\TestCase;

class TenantOwnershipGuardTest extends TestCase
{
    public function test_skips_when_product_or_tenant_missing(): void
    {
        TenantOwnershipGuard::assertProductBelongsToTenant(null, 101);
        TenantOwnershipGuard::assertProductBelongsToTenant('x', null);
        $this->assertTrue(true);
    }
}
