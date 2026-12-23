<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\Order;
use App\Models\User;
use Tests\TestCase;

class SalePixPayerDetailsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
        ]);
    }

    public function test_seller_sales_list_includes_pix_payer_fields(): void
    {
        $seller = User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
            'account_status' => 'approved',
            'kyc_status' => User::KYC_APPROVED,
        ]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $product = $this->createTestProduct(['tenant_id' => $seller->id]);

        $order = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 19.90,
            'email' => 'buyer@test.com',
            'cpf' => '11144477735',
            'payment_method' => 'pix',
            'gateway' => 'pushinpay',
            'metadata' => [
                'pix_payer_name' => 'Luana Jaqueline Nanzer',
                'pix_payer_document' => '37342724831',
            ],
        ]);

        $this->actingAs($seller)
            ->get(route('vendas.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Vendas/Index')
                ->where('vendas.data.0.id', $order->id)
                ->where('vendas.data.0.payer_name', 'Luana Jaqueline Nanzer')
                ->where('vendas.data.0.payer_document', '373.427.248-31')
            );
    }

    public function test_platform_transactions_include_pix_payer_fields(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $product = $this->createTestProduct(['tenant_id' => $seller->id]);

        $order = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 5,
            'email' => 'buyer@test.com',
            'cpf' => '11144477735',
            'payment_method' => 'pix',
            'gateway' => 'okto',
            'metadata' => [
                'pix_payer_name' => 'Jamil Abrão Sobrinho',
                'pix_payer_document' => '01578807611',
            ],
        ]);

        $this->actingAs($admin)
            ->get(route('plataforma.transacoes.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Platform/Transactions/Index')
                ->where('orders.data.0.id', $order->id)
                ->where('orders.data.0.payer_name', 'Jamil Abrão Sobrinho')
                ->where('orders.data.0.payer_document', '015.788.076-11')
            );
    }

    public function test_pixgo_sale_detail_uses_payer_name_and_cpf_instead_of_placeholder(): void
    {
        $seller = User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
            'account_status' => 'approved',
            'kyc_status' => User::KYC_APPROVED,
        ]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        $order = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => null,
            'product_id' => null,
            'status' => 'completed',
            'amount' => 10,
            'email' => 'pixgo+2f36aef7-83fe-4a83-a8de-3c455812dfaf@pixgo.local',
            'cpf' => null,
            'payment_method' => 'pix',
            'gateway' => 'okto',
            'metadata' => [
                'source' => 'pixgo',
                'consumer_name' => 'Comprador',
                'pix_payer_name' => 'Jamil Abrão Sobrinho',
                'pix_payer_document' => '01578807611',
            ],
        ]);

        $this->actingAs($seller)
            ->get(route('vendas.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Vendas/Index')
                ->where('vendas.data.0.id', $order->id)
                ->where('vendas.data.0.customer_name', 'Jamil Abrão Sobrinho')
                ->where('vendas.data.0.cpf', '015.788.076-11')
                ->where('vendas.data.0.email', null)
                ->where('vendas.data.0.payer_name', 'Jamil Abrão Sobrinho')
                ->where('vendas.data.0.payer_document', '015.788.076-11')
            );
    }

    public function test_vakinha_sale_detail_uses_payer_cpf_when_donor_cpf_is_empty(): void
    {
        $seller = User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
            'account_status' => 'approved',
            'kyc_status' => User::KYC_APPROVED,
        ]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        $order = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => null,
            'product_id' => null,
            'status' => 'completed',
            'amount' => 20,
            'email' => 'doador@test.com',
            'cpf' => null,
            'payment_method' => 'pix',
            'gateway' => 'woovi',
            'metadata' => [
                'source' => 'vakinha',
                'consumer_name' => 'Maria Doadora',
                'vakinha_campaign_title' => 'Campanha Teste',
                'pix_payer_name' => 'Jamil Abrão Sobrinho',
                'pix_payer_document' => '01578807611',
            ],
        ]);

        $this->actingAs($seller)
            ->get(route('vendas.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Vendas/Index')
                ->where('vendas.data.0.id', $order->id)
                ->where('vendas.data.0.customer_name', 'Maria Doadora')
                ->where('vendas.data.0.cpf', '015.788.076-11')
                ->where('vendas.data.0.email', 'doador@test.com')
                ->where('vendas.data.0.payer_name', 'Jamil Abrão Sobrinho')
                ->where('vendas.data.0.payer_document', '015.788.076-11')
            );
    }
}
