<?php

namespace Tests\Unit;

use App\Models\GatewayCredential;
use App\Support\CheckoutDisplayCurrency;
use Tests\TestCase;

class CheckoutDisplayCurrencyTest extends TestCase
{
    public function test_checkout_lists_only_brl_without_foreign_capable_acquirer(): void
    {
        $this->connectGateway('cajupay');

        $this->assertFalse(CheckoutDisplayCurrency::allowsForeign(1));
        $this->assertSame(['BRL'], array_column(CheckoutDisplayCurrency::forCheckout(1), 'code'));
        $this->assertSame('BRL', CheckoutDisplayCurrency::normalizeForTenant('USD', 1));
    }

    public function test_disabled_stripe_does_not_unlock_foreign_currencies(): void
    {
        $this->connectGateway('stripe', enabled: false);

        $this->assertFalse(CheckoutDisplayCurrency::allowsForeign(1));
        $this->assertSame('BRL', CheckoutDisplayCurrency::normalizeForTenant('EUR', 1));
    }

    public function test_connected_xpag_unlocks_configured_checkout_currencies(): void
    {
        $this->connectGateway('xpag');

        $this->assertTrue(CheckoutDisplayCurrency::allowsForeign(1));
        $codes = array_column(CheckoutDisplayCurrency::forCheckout(1), 'code');
        $this->assertContains('BRL', $codes);
        $this->assertContains('USD', $codes);
        $this->assertContains('EUR', $codes);
        $this->assertSame('USD', CheckoutDisplayCurrency::normalizeForTenant('USD', 1));
    }

    public function test_connected_paypal_unlocks_foreign_currencies(): void
    {
        $this->connectGateway('paypal');

        $this->assertTrue(CheckoutDisplayCurrency::allowsForeign(1));
        $this->assertSame('EUR', CheckoutDisplayCurrency::normalizeForTenant('EUR', 1));
    }

    private function connectGateway(string $slug, bool $enabled = true): void
    {
        $credential = new GatewayCredential([
            'tenant_id' => null,
            'gateway_slug' => $slug,
            'is_connected' => true,
            'is_enabled' => $enabled,
        ]);
        $credential->setEncryptedCredentials(['token' => 'test']);
        $credential->save();
    }
}
