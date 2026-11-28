<?php

namespace Tests\Unit;

use App\Support\ExternalSalesPageUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExternalSalesPageUrlTest extends TestCase
{
    public function test_accepts_public_https_url_with_query_and_fragment(): void
    {
        $this->assertNull(ExternalSalesPageUrl::rejectionReason('https://vendas.example.com/oferta?utm_source=base&x=1#topo'));
        $this->assertTrue(ExternalSalesPageUrl::isAllowed('https://vendas.example.com/oferta?utm_source=base&x=1#topo'));
    }

    #[DataProvider('rejectedUrls')]
    public function test_rejects_urls_that_are_not_public_https(string $url): void
    {
        $this->assertNotNull(ExternalSalesPageUrl::rejectionReason($url));
        $this->assertFalse(ExternalSalesPageUrl::isAllowed($url));
    }

    public static function rejectedUrls(): array
    {
        return [
            'http' => ['http://vendas.example.com/oferta'],
            'localhost' => ['https://localhost/oferta'],
            'localhost subdomain' => ['https://app.localhost/oferta'],
            'loopback' => ['https://127.0.0.1/oferta'],
            'ipv6 loopback' => ['https://[::1]/oferta'],
            'private 10' => ['https://10.1.2.3/oferta'],
            'private 192' => ['https://192.168.0.8/oferta'],
            'private 172' => ['https://172.16.0.4/oferta'],
            'link local' => ['https://169.254.169.254/latest'],
            'cgnat' => ['https://100.64.0.5/oferta'],
            'credentials' => ['https://user:secret@vendas.example.com/oferta'],
            'user only' => ['https://user@vendas.example.com/oferta'],
            'empty' => [''],
            'not a url' => ['pagina de vendas'],
            'single label' => ['https://intranet/oferta'],
            'local suffix' => ['https://loja.internal/oferta'],
        ];
    }
}
