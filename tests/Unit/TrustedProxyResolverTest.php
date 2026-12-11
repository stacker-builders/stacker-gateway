<?php

namespace Tests\Unit;

use App\Support\CloudflareIpRanges;
use App\Support\TrustedProxyResolver;
use PHPUnit\Framework\TestCase;

class TrustedProxyResolverTest extends TestCase
{
    public function test_star_is_private_hops_not_a_wildcard_token(): void
    {
        $resolved = TrustedProxyResolver::resolve('*', 'production');

        $this->assertIsArray($resolved);
        $this->assertNotContains('*', $resolved);
        $this->assertContains('172.16.0.0/12', $resolved);
        $this->assertNotContains('0.0.0.0/0', $resolved);
    }

    public function test_empty_production_trusts_private_hops_only(): void
    {
        $resolved = TrustedProxyResolver::resolve(null, 'production');

        $this->assertSame(TrustedProxyResolver::privateHops(), $resolved);
    }

    public function test_empty_local_keeps_laravel_caller_wildcard(): void
    {
        $this->assertSame('*', TrustedProxyResolver::resolve('', 'local'));
    }

    public function test_explicit_list_is_preserved(): void
    {
        $this->assertSame(
            ['203.0.113.10', '198.51.100.0/24'],
            TrustedProxyResolver::resolve('203.0.113.10, 198.51.100.0/24', 'production')
        );
    }

    public function test_cloudflare_ranges_match_published_edges_and_reject_clients(): void
    {
        $this->assertTrue(CloudflareIpRanges::contains('104.16.1.1'));
        $this->assertTrue(CloudflareIpRanges::contains('2606:4700:4700::1111'));
        $this->assertFalse(CloudflareIpRanges::contains('201.17.45.9'));
        $this->assertFalse(CloudflareIpRanges::contains('172.18.0.8'));
        $this->assertFalse(CloudflareIpRanges::contains('not-an-ip'));
    }
}
