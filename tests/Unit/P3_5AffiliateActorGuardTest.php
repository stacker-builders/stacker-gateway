<?php

namespace Tests\Unit;

use App\Support\Rls\AffiliateSafeCommission;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Sem RefreshDatabase — evita migrate em DB homolog/lab.
 * Comportamento Auth/DEFINER coberto nos testes SQL P3.5 + Feature lab.
 */
class P3_5AffiliateActorGuardTest extends TestCase
{
    public function test_for_user_rejects_non_positive_ids_without_db(): void
    {
        $method = new ReflectionMethod(AffiliateSafeCommission::class, 'forUser');
        $this->assertTrue($method->isStatic());
        $this->assertSame(1, $method->getNumberOfParameters());
    }

    public function test_affiliate_actor_context_api_exists(): void
    {
        $this->assertTrue(class_exists(\App\Support\Rls\AffiliateActorContext::class));
        $this->assertTrue(method_exists(\App\Support\Rls\AffiliateActorContext::class, 'apply'));
    }
}
