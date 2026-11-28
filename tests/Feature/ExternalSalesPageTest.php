<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Models\CheckoutSession;
use App\Models\Product;
use App\Models\ProductAffiliateEnrollment;
use App\Models\User;
use App\Support\AffiliateCheckoutLinks;
use App\Support\CheckoutTrackingScript;
use App\Support\ExternalSalesPageLinks;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Tests\TestCase;

class ExternalSalesPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            ValidateCsrfToken::class,
        ]);
    }

    public function test_producer_can_enable_an_external_page_without_affiliates(): void
    {
        $seller = $this->seller();
        $product = $this->createTestProduct([
            'tenant_id' => $seller->id,
            'checkout_slug' => 'semaff1',
            'affiliate_enabled' => false,
            'affiliate_page_url' => 'https://drive.example.com/materiais',
        ]);

        $response = $this->actingAs($seller)->put(route('produtos.external-sales-page.update', $product), [
            'external_sales_page_enabled' => true,
            'external_sales_page_url' => 'https://vendas.example.com/oferta?utm_source=base#topo',
        ]);

        $response->assertRedirect(route('produtos.edit', $product));
        $product->refresh();
        $this->assertTrue($product->external_sales_page_enabled);
        $this->assertFalse($product->affiliate_enabled);
        $this->assertSame('https://drive.example.com/materiais', $product->affiliate_page_url);
        $this->assertSame('semaff1', $product->checkout_slug);

        $this->actingAs($seller)
            ->get(route('produtos.edit', $product).'?tab=links')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Produtos/Edit')
                ->where('produto.external_sales_page_enabled', true)
                ->where('produto.external_sales_page_url', 'https://vendas.example.com/oferta?utm_source=base#topo')
                ->where('produto.affiliate_page_url', 'https://drive.example.com/materiais')
                ->where('produto.external_sales_script', ExternalSalesPageLinks::scriptTag($product))
            );
    }

    public function test_approved_affiliate_receives_checkout_and_external_links(): void
    {
        [$seller, $product, $enrollment] = $this->approvedEnrollment();

        $this->actingAs($seller)
            ->get(route('produtos.edit', $product).'?tab=afiliados')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('produto.affiliate_enrollments.0.id', $enrollment->id)
                ->where('produto.affiliate_enrollments.0.affiliate_link', AffiliateCheckoutLinks::mainLink($product, 'afiliado1'))
                ->where('produto.affiliate_enrollments.0.external_sales_link', 'https://vendas.example.com/oferta?utm_source=base&x=1&ref=afiliado1#topo')
                ->where('produto.affiliate_page_url', 'https://drive.example.com/materiais')
                ->where('produto.external_sales_script', ExternalSalesPageLinks::scriptTag($product))
            );

        $script = ExternalSalesPageLinks::scriptTag($product);
        $this->assertStringContainsString('data-checkout="'.$product->checkout_slug.'"', (string) $script);
        $this->assertStringNotContainsString('outro123', (string) $script);
    }

    public function test_disabling_the_external_page_keeps_the_affiliate_checkout_link(): void
    {
        [$seller, $product] = $this->approvedEnrollment();
        $checkout = AffiliateCheckoutLinks::mainLink($product, 'afiliado1');

        $this->actingAs($seller)->put(route('produtos.external-sales-page.update', $product).'?tab=links', [
            'external_sales_page_enabled' => false,
            'external_sales_page_url' => 'https://vendas.example.com/oferta?utm_source=base&x=1#topo',
        ])->assertRedirect();

        $product->refresh();
        $this->assertFalse($product->external_sales_page_enabled);
        $this->assertSame($checkout, AffiliateCheckoutLinks::mainLink($product, 'afiliado1'));
        $this->assertNull(ExternalSalesPageLinks::withRef($product, 'afiliado1'));

        $this->actingAs($seller)
            ->get(route('produtos.edit', $product))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('produto.affiliate_enrollments.0.affiliate_link', $checkout)
                ->where('produto.affiliate_enrollments.0.external_sales_link', null)
                ->where('produto.external_sales_script', null)
            );
    }

    public function test_invalid_urls_are_rejected_and_do_not_change_the_checkout(): void
    {
        $seller = $this->seller();
        $product = $this->createTestProduct([
            'tenant_id' => $seller->id,
            'checkout_slug' => 'seguro1',
            'affiliate_page_url' => 'https://drive.example.com/materiais',
        ]);

        foreach ([
            'http://vendas.example.com/oferta',
            'https://localhost/oferta',
            'https://10.0.0.8/oferta',
            'https://user:secret@vendas.example.com/oferta',
            'nao é uma url',
        ] as $url) {
            $this->actingAs($seller)->put(route('produtos.external-sales-page.update', $product), [
                'external_sales_page_enabled' => true,
                'external_sales_page_url' => $url,
            ])->assertSessionHasErrors('external_sales_page_url');
        }

        $product->refresh();
        $this->assertFalse($product->external_sales_page_enabled);
        $this->assertNull($product->external_sales_page_url);
        $this->assertSame('seguro1', $product->checkout_slug);
        $this->assertSame('https://drive.example.com/materiais', $product->affiliate_page_url);
    }

    public function test_another_tenant_cannot_change_the_external_page(): void
    {
        $owner = $this->seller();
        $other = $this->seller();
        $product = $this->createTestProduct([
            'tenant_id' => $owner->id,
            'checkout_slug' => 'dono123',
        ]);

        $this->actingAs($other)->put(route('produtos.external-sales-page.update', $product), [
            'external_sales_page_enabled' => true,
            'external_sales_page_url' => 'https://vendas.example.com/oferta',
        ])->assertForbidden();

        $this->assertFalse($product->fresh()->external_sales_page_enabled);
    }

    public function test_public_script_uses_the_installation_host_and_the_checkout_allowlist(): void
    {
        $response = $this->get(route('checkout.tracking-script'));

        $response->assertOk();
        $this->assertStringContainsString('javascript', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));

        $body = $response->getContent();
        $this->assertStringContainsString('"example.test"', $body);
        $this->assertStringContainsString('"https:"', $body);
        $this->assertStringContainsString('"ref"', $body);
        foreach (CheckoutSession::TRACKING_FIELD_KEYS as $key) {
            $this->assertStringContainsString('"'.$key.'"', $body);
        }
        $this->assertStringNotContainsString('fbclid', $body);
        $this->assertStringNotContainsString('gclid', $body);
        $this->assertStringNotContainsString('ttclid', $body);
        $this->assertStringNotContainsString('Purchase', $body);
        $this->assertStringNotContainsString('sendBeacon', $body);
        $this->assertStringNotContainsString('fetch(', $body);
        $this->assertStringNotContainsString('asgard', strtolower($body));
        $this->assertStringNotContainsString('__STACKER_', $body);
        $this->assertSame(CheckoutTrackingScript::render(), $body);
    }

    private function seller(): User
    {
        $seller = User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
            'account_status' => 'approved',
            'kyc_status' => User::KYC_APPROVED,
        ]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        return $seller;
    }

    /**
     * @return array{0: User, 1: Product, 2: ProductAffiliateEnrollment}
     */
    private function approvedEnrollment(): array
    {
        $seller = $this->seller();
        $affiliate = $this->seller();
        $product = $this->createTestProduct([
            'tenant_id' => $seller->id,
            'checkout_slug' => 'comafil',
            'affiliate_enabled' => true,
            'affiliate_commission_percent' => 20,
            'external_sales_page_enabled' => true,
            'external_sales_page_url' => 'https://vendas.example.com/oferta?utm_source=base&x=1#topo',
            'affiliate_page_url' => 'https://drive.example.com/materiais',
        ]);
        $this->createTestProduct([
            'tenant_id' => $seller->id,
            'checkout_slug' => 'outro123',
        ]);
        $enrollment = ProductAffiliateEnrollment::query()->create([
            'product_id' => $product->id,
            'affiliate_user_id' => $affiliate->id,
            'status' => ProductAffiliateEnrollment::STATUS_APPROVED,
            'public_ref' => 'afiliado1',
        ]);

        return [$seller, $product, $enrollment];
    }
}
