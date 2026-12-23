<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\MedDispute;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Tests\TestCase;

class PlatformMedDisputeChargebackDefenseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
            ValidateCsrfToken::class,
        ]);
    }

    public function test_dispute_show_points_emitir_contestacao_to_chargeback_pdf(): void
    {
        $admin = $this->platformAdmin();
        ['customer' => $customer, 'dispute' => $dispute] = $this->disputeWithOrder();

        $this->actingAs($admin)
            ->get(route('plataforma.disputas.show', $dispute))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Platform/MedDisputes/Show')
                ->where('dispute.contestacao_url', route('plataforma.disputas.contestacao', $dispute))
                ->where('dispute.customer.name', $customer->name)
                ->where('dispute.customer.email', 'buyer-med@example.com')
            );
    }

    public function test_admin_downloads_same_chargeback_defense_pdf_from_dispute(): void
    {
        $admin = $this->platformAdmin();
        ['order' => $order, 'dispute' => $dispute] = $this->disputeWithOrder();

        $fromDispute = $this->actingAs($admin)->get(route('plataforma.disputas.contestacao', $dispute));
        $fromCustomer = $this->actingAs($admin)->get(route('plataforma.clientes.contestacao', [
            'user' => $order->user_id,
            'order' => $order->id,
        ]));

        $fromDispute->assertOk();
        $fromDispute->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $fromDispute->getContent());

        $fromCustomer->assertOk();
        $this->assertStringContainsString('DEFESA ADMINISTRATIVA', $this->pdfText($fromDispute->getContent()));
        $this->assertStringContainsString('DEFESA ADMINISTRATIVA', $this->pdfText($fromCustomer->getContent()));
        $this->assertStringContainsString('buyer-med@example.com', $this->pdfText($fromDispute->getContent()));
    }

    public function test_seller_cannot_download_dispute_chargeback_defense(): void
    {
        ['seller' => $seller, 'dispute' => $dispute] = $this->disputeWithOrder();

        $this->actingAs($seller)
            ->get(route('plataforma.disputas.contestacao', $dispute))
            ->assertForbidden();
    }

    private function platformAdmin(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
        ]);
    }

    /**
     * @return array{seller: User, customer: User, order: Order, dispute: MedDispute}
     */
    private function disputeWithOrder(): array
    {
        $seller = User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
            'account_status' => 'approved',
        ]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        $product = $this->createTestProduct([
            'tenant_id' => (int) $seller->id,
            'name' => 'Produto MED',
        ]);

        $customer = User::factory()->create([
            'role' => User::ROLE_CLIENTE,
            'tenant_id' => null,
            'email' => 'buyer-med@example.com',
        ]);

        $order = Order::create([
            'tenant_id' => (int) $seller->id,
            'user_id' => $customer->id,
            'product_id' => $product->id,
            'status' => 'disputed',
            'amount' => 19.90,
            'email' => $customer->email,
            'payment_method' => 'pix',
            'gateway' => 'pushinpay',
        ]);

        $dispute = MedDispute::create([
            'order_id' => $order->id,
            'tenant_id' => (int) $seller->id,
            'responsible_party' => MedDispute::PARTY_PLATFORM,
            'cajupay_dispute_id' => 'contestacao-med-1',
            'status' => MedDispute::STATUS_OPEN,
            'amount_cents' => 1990,
            'reason' => 'Contestação do pagador',
            'opened_at' => now(),
        ]);

        return compact('seller', 'customer', 'order', 'dispute');
    }

    private function pdfText(string $binary): string
    {
        $converted = @iconv('ISO-8859-1', 'UTF-8//IGNORE', $binary);

        return $converted !== false ? $converted : $binary;
    }
}
