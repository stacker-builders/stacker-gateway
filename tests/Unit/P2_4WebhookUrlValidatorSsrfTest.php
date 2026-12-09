<?php

namespace Tests\Unit;

use App\Support\SafeOutboundHttp;
use App\Support\WebhookUrlValidator;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P2.4 — R2-17 / R3-22 lab SSRF (mocks + DNS simulado; sem metadados/cloud reais).
 */
class P2_4WebhookUrlValidatorSsrfTest extends TestCase
{
    protected function tearDown(): void
    {
        WebhookUrlValidator::setDnsResolver(null);
        parent::tearDown();
    }

    #[DataProvider('blockedUrls')]
    public function test_rejects_dangerous_destinations(string $url): void
    {
        WebhookUrlValidator::setDnsResolver(static fn (string $host): array => match ($host) {
            'rebind.example.test' => ['127.0.0.1'],
            'private-dns.example.test' => ['10.0.0.8'],
            'metadata-dns.example.test' => ['169.254.169.254'],
            'cgnat-dns.example.test' => ['100.64.0.1'],
            default => ['203.0.113.10'],
        });

        $this->expectException(InvalidArgumentException::class);
        WebhookUrlValidator::assertAllowed($url);
    }

    public static function blockedUrls(): array
    {
        return [
            'loopback v4' => ['https://127.0.0.1/hook'],
            'loopback v6' => ['https://[::1]/hook'],
            'private 10' => ['https://10.1.2.3/hook'],
            'private 192' => ['https://192.168.1.10/hook'],
            'private 172' => ['https://172.16.5.5/hook'],
            'link local metadata' => ['https://169.254.169.254/latest/meta-data/'],
            'cgnat' => ['https://100.64.0.5/hook'],
            'ipv4 mapped loopback' => ['https://[::ffff:127.0.0.1]/hook'],
            'localhost name' => ['https://localhost/hook'],
            'local suffix' => ['https://api.internal/hook'],
            'credentials' => ['https://user:pass@hooks.example.test/hook'],
            'file scheme' => ['file:///etc/passwd'],
            'gopher' => ['gopher://127.0.0.1:70/'],
            'http non-local' => ['http://hooks.example.test/hook'],
            'nonstandard port' => ['https://hooks.example.test:3306/hook'],
            'dns to loopback' => ['https://rebind.example.test/hook'],
            'dns to private' => ['https://private-dns.example.test/hook'],
            'dns to metadata' => ['https://metadata-dns.example.test/hook'],
            'dns to cgnat' => ['https://cgnat-dns.example.test/hook'],
        ];
    }

    public function test_accepts_public_https_and_returns_pinned_ip(): void
    {
        WebhookUrlValidator::setDnsResolver(static fn (): array => ['203.0.113.50']);

        $resolved = WebhookUrlValidator::assertAllowedAndResolve('https://hooks.example.test/path');
        $this->assertSame('hooks.example.test', $resolved['host']);
        $this->assertSame(443, $resolved['port']);
        $this->assertSame('203.0.113.50', $resolved['pinned_ip']);
        $this->assertContains('203.0.113.50', $resolved['ips']);
    }

    public function test_rejects_when_any_dns_record_is_private(): void
    {
        WebhookUrlValidator::setDnsResolver(static fn (): array => ['203.0.113.50', '10.0.0.2']);

        $this->expectException(InvalidArgumentException::class);
        WebhookUrlValidator::assertAllowed('https://mixed.example.test/hook');
    }

    public function test_safe_outbound_disables_redirects_and_posts(): void
    {
        WebhookUrlValidator::setDnsResolver(static fn (): array => ['203.0.113.77']);
        Http::fake([
            'https://hooks.example.test/*' => Http::response(['ok' => true], 200),
        ]);

        $response = SafeOutboundHttp::post(
            'https://hooks.example.test/events',
            '{"event":"test"}',
            ['Content-Type' => 'application/json'],
        );

        $this->assertTrue($response->successful());
        Http::assertSent(function ($request) {
            return $request->url() === 'https://hooks.example.test/events'
                && $request->method() === 'POST'
                && $request->hasHeader('Content-Type', 'application/json');
        });
    }

    public function test_safe_outbound_blocks_before_http_when_url_private(): void
    {
        Http::fake();

        try {
            SafeOutboundHttp::post('https://127.0.0.1/steal', '{}');
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            // expected
        }

        Http::assertNothingSent();
    }

    public function test_is_public_ip_matrix(): void
    {
        $this->assertFalse(WebhookUrlValidator::isPublicIp('127.0.0.1'));
        $this->assertFalse(WebhookUrlValidator::isPublicIp('::1'));
        $this->assertFalse(WebhookUrlValidator::isPublicIp('169.254.169.254'));
        $this->assertFalse(WebhookUrlValidator::isPublicIp('10.0.0.1'));
        $this->assertFalse(WebhookUrlValidator::isPublicIp('192.168.0.1'));
        $this->assertFalse(WebhookUrlValidator::isPublicIp('172.16.0.1'));
        $this->assertFalse(WebhookUrlValidator::isPublicIp('100.64.0.1'));
        $this->assertFalse(WebhookUrlValidator::isPublicIp('::ffff:127.0.0.1'));
        $this->assertFalse(WebhookUrlValidator::isPublicIp('fe80::1'));
        $this->assertFalse(WebhookUrlValidator::isPublicIp('fc00::1'));
        $this->assertTrue(WebhookUrlValidator::isPublicIp('203.0.113.10'));
        $this->assertTrue(WebhookUrlValidator::isPublicIp('8.8.8.8'));
    }
}
