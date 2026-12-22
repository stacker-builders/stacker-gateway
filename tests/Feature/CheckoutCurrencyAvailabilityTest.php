<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Models\GatewayCredential;
use App\Models\User;
use Tests\TestCase;

class CheckoutCurrencyAvailabilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureInstalled::class]);
    }

    public function test_checkout_shows_only_brl_without_multi_currency_or_global_acquirer(): void
    {
        User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
            'tenant_id' => 1,
        ]);
        $this->connectGateway('cajupay');

        $product = $this->createTestProduct([
            'checkout_slug' => 'brlonly1',
        ]);

        $this->get('/c/'.$product->checkout_slug)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Checkout/Show')
                ->has('currencies', 1)
                ->where('currencies.0.code', 'BRL')
                ->where('suggested_currency', 'BRL')
            );
    }

    public function test_checkout_keeps_foreign_currencies_when_mercadopago_is_active(): void
    {
        User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
            'tenant_id' => 1,
        ]);
        $this->connectGateway('mercadopago');

        $product = $this->createTestProduct([
            'checkout_slug' => 'mpcurr1',
        ]);

        $this->get('/c/'.$product->checkout_slug)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Checkout/Show')
                ->where('currencies.0.code', 'BRL')
                ->where('currencies.1.code', 'USD')
                ->where('currencies.2.code', 'EUR')
            );
    }

    private function connectGateway(string $slug): void
    {
        $credential = new GatewayCredential([
            'tenant_id' => null,
            'gateway_slug' => $slug,
            'is_connected' => true,
            'is_enabled' => true,
        ]);
        $credential->setEncryptedCredentials(['token' => 'test']);
        $credential->save();
    }
}
