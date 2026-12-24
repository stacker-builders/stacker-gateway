<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Withdrawal;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SellerPerformanceDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
            ValidateCsrfToken::class,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_performance_tab_uses_paid_product_sales_and_compares_previous_month(): void
    {
        if (! Schema::hasTable('orders')) {
            $this->markTestSkipped('orders table');
        }

        Setting::set('merchant_fee_rules', [
            'pix' => ['percent' => 0, 'fixed' => 0],
            'card' => ['percent' => 0, 'fixed' => 0],
            'boleto' => ['percent' => 0, 'fixed' => 0],
            'withdrawal' => ['percent' => 0, 'fixed' => 0],
        ], null);

        $seller = $this->infoprodutor();
        $buyer = User::factory()->create(['role' => User::ROLE_CLIENTE]);
        $product = $this->createTestProduct(['tenant_id' => $seller->id]);

        $this->order($seller, $buyer, $product, 100, '2026-11-10 10:00:00', '52998224725');
        $this->order($seller, $buyer, $product, 150, '2026-12-21 10:00:00', '52998224725');
        $this->order($seller, $buyer, $product, 50, '2026-12-22 11:00:00', '04252011000110');
        $this->order($seller, $buyer, $product, 999, '2026-12-22 12:00:00', '52998224725', [
            'metadata' => ['source' => 'vakinha'],
        ]);

        if (Schema::hasTable('withdrawals')) {
            Withdrawal::query()->create([
                'tenant_id' => $seller->id,
                'user_id' => $seller->id,
                'amount' => 40,
                'fee_amount' => 0,
                'net_amount' => 40,
                'bucket' => 'pix',
                'status' => 'paid',
                'currency' => 'BRL',
            ])->forceFill([
                'created_at' => Carbon::parse('2026-12-15 09:00:00'),
                'updated_at' => Carbon::parse('2026-12-15 09:00:00'),
            ])->save();
        }

        $this->actingAs($seller)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Index')
                ->where('performance', null)
            );

        $this->actingAs($seller)
            ->get('/dashboard?aba=desempenho&mes=12&ano=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Index')
                ->where('performance.month', 12)
                ->where('performance.year', 2026)
                ->where('performance.kpis.revenue.value', 200)
                ->where('performance.kpis.paid_sales.value', 2)
                ->where('performance.kpis.ticket.value', 100)
                ->where('performance.kpis.revenue.hint', '+100,0% vs mês anterior')
                ->where('performance.highlights.days_with_sale', 2)
                ->where('performance.buyers.items.0.key', 'pf')
                ->where('performance.buyers.items.0.amount', 150)
                ->where('performance.buyers.items.1.key', 'pj')
                ->where('performance.buyers.items.1.amount', 50)
            );

        $this->actingAs($seller)
            ->get('/dashboard?aba=desempenho&mes=11&ano=2026')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('performance.kpis.revenue.value', 100)
                ->where('performance.kpis.revenue.hint', 'Primeiro mês com vendas')
            );
    }

    private function infoprodutor(): User
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $attrs = ['tenant_id' => $seller->id, 'account_status' => 'approved'];
        if (Schema::hasColumn('users', 'kyc_status')) {
            $attrs['kyc_status'] = User::KYC_APPROVED;
        }
        $seller->forceFill($attrs)->save();

        return $seller->fresh();
    }

    private function order(User $seller, User $buyer, $product, float $amount, string $when, string $document, array $overrides = []): void
    {
        $order = Order::create(array_merge([
            'tenant_id' => $seller->id,
            'user_id' => $buyer->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => $amount,
            'email' => $buyer->email,
            'cpf' => $document,
            'payment_method' => 'pix',
            'gateway' => 'efi',
            'metadata' => [],
        ], $overrides));

        $order->forceFill([
            'created_at' => Carbon::parse($when),
            'updated_at' => Carbon::parse($when),
        ])->save();
    }
}
