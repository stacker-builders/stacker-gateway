<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Support\AffiliateCheckoutLinks;
use App\Support\ExternalSalesPageLinks;
use Tests\TestCase;

class ExternalSalesPageLinksTest extends TestCase
{
    public function test_affiliate_ref_keeps_existing_query_and_fragment(): void
    {
        $product = $this->productWithPage('https://vendas.example.com/oferta?utm_source=base&x=1#topo', false);

        $link = ExternalSalesPageLinks::withRef($product, 'afiliado1');

        $this->assertSame(
            'https://vendas.example.com/oferta?utm_source=base&x=1&ref=afiliado1#topo',
            $link
        );
    }

    public function test_existing_ref_on_the_registered_url_is_replaced_for_that_affiliate(): void
    {
        $product = $this->productWithPage('https://vendas.example.com/oferta?ref=outro&utm_source=base#topo', false);

        $this->assertSame(
            'https://vendas.example.com/oferta?ref=afiliado1&utm_source=base#topo',
            ExternalSalesPageLinks::withRef($product, 'afiliado1')
        );
    }

    public function test_page_works_without_the_affiliate_program(): void
    {
        $product = $this->productWithPage('https://vendas.example.com/oferta', false);

        $this->assertFalse($product->affiliate_enabled);
        $this->assertNotNull(ExternalSalesPageLinks::scriptTag($product));
        $this->assertStringContainsString('data-checkout="'.$product->checkout_slug.'"', ExternalSalesPageLinks::scriptTag($product));
    }

    public function test_script_lists_only_the_checkouts_of_this_product(): void
    {
        $product = $this->productWithPage('https://vendas.example.com/oferta', false);
        $other = $this->createTestProduct([
            'tenant_id' => $product->tenant_id,
            'checkout_slug' => 'outro123',
        ]);

        $script = ExternalSalesPageLinks::scriptTag($product);

        $this->assertStringContainsString($product->checkout_slug, (string) $script);
        $this->assertStringNotContainsString($other->checkout_slug, (string) $script);
    }

    public function test_disabling_the_page_keeps_the_direct_checkout_link(): void
    {
        $product = $this->productWithPage('https://vendas.example.com/oferta?utm_source=base#topo', true);
        $checkout = AffiliateCheckoutLinks::mainLink($product, 'afiliado1');

        $product->external_sales_page_enabled = false;
        $product->save();

        $this->assertNull(ExternalSalesPageLinks::withRef($product->fresh(), 'afiliado1'));
        $this->assertNull(ExternalSalesPageLinks::scriptTag($product->fresh()));
        $this->assertSame($checkout, AffiliateCheckoutLinks::mainLink($product->fresh(), 'afiliado1'));
        $this->assertStringContainsString('/c/'.$product->checkout_slug, (string) $checkout);
        $this->assertStringContainsString('ref=afiliado1', (string) $checkout);
    }

    private function productWithPage(string $url, bool $affiliates): Product
    {
        return $this->createTestProduct([
            'checkout_slug' => 'pagina1',
            'affiliate_enabled' => $affiliates,
            'external_sales_page_enabled' => true,
            'external_sales_page_url' => $url,
        ]);
    }
}
