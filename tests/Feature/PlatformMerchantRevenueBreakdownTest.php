<?php

namespace Tests\Feature;

use App\Models\ApiApplication;
use App\Models\Order;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\MerchantWithdrawalService;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PlatformMerchantRevenueBreakdownTest extends TestCase
{
    public function test_merchant_show_includes_revenue_breakdown_by_channel(): void
    {
        if (! Schema::hasColumn('orders', 'api_application_id')) {
            $this->markTestSkipped('orders.api_application_id');
        }

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        $product = $this->createTestProduct(['tenant_id' => $seller->id]);

        $apiApp = ApiApplication::create([
            'tenant_id' => $seller->id,
            'name' => 'API Test',
            'slug' => ApiApplication::SLUG_GLOBAL_PIX_API,
            'api_key_hash' => ApiApplication::hashApiKey('test-key'),
            'is_active' => true,
        ]);

        $checkoutOrder = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 100.00,
            'gateway' => 'stripe',
            'approved_manually' => false,
            'email' => 'checkout@test.com',
            'api_application_id' => null,
        ]);

        $apiOrder = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => null,
            'api_application_id' => $apiApp->id,
            'status' => 'completed',
            'amount' => 250.00,
            'gateway' => 'spacepag',
            'payment_method' => 'pix',
            'approved_manually' => false,
            'email' => 'api@test.com',
            'metadata' => ['source' => 'api'],
        ]);

        Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 99.00,
            'gateway' => 'manual',
            'approved_manually' => false,
            'email' => 'manual@test.com',
        ]);

        Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 50.00,
            'gateway' => 'stripe',
            'approved_manually' => true,
            'email' => 'manual-approval@test.com',
        ]);

        if (Schema::hasTable('wallet_transactions')) {
            WalletTransaction::create([
                'tenant_id' => $seller->id,
                'order_id' => $checkoutOrder->id,
                'bucket' => 'pix',
                'type' => WalletTransaction::TYPE_CREDIT_SALE,
                'amount_gross' => 100.00,
                'amount_fee' => 5.00,
                'amount_net' => 95.00,
            ]);
            WalletTransaction::create([
                'tenant_id' => $seller->id,
                'order_id' => $apiOrder->id,
                'bucket' => 'pix',
                'type' => WalletTransaction::TYPE_CREDIT_SALE,
                'amount_gross' => 250.00,
                'amount_fee' => 12.50,
                'amount_net' => 237.50,
            ]);
        }

        $response = $this->actingAs($admin)->get(route('plataforma.usuarios.show', $seller));

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->component('Platform/Users/Show')
            ->where('merchant.vendas_totais', 350)
            ->where('revenue_breakdown.checkout.gross', 100)
            ->where('revenue_breakdown.checkout.count', 1)
            ->where('revenue_breakdown.api_pix.gross', 250)
            ->where('revenue_breakdown.api_pix.count', 1)
            ->where('revenue_breakdown.total.gross', 350)
            ->where('revenue_breakdown.total.count', 2)
            ->when(
                Schema::hasTable('wallet_transactions') && Schema::hasTable('withdrawals'),
                fn ($p) => $p
                    ->where('revenue_breakdown.checkout.fees', 5)
                    ->where('revenue_breakdown.api_pix.fees', 12.5)
                    ->where('revenue_breakdown.total.fees', 17.5)
                    ->where('platform_fees.entry_fees', 17.5)
                    ->where('platform_fees.withdrawal_fees', 0)
                    ->where('platform_fees.total_fees', 17.5)
                    ->where('platform_fees.sales_count', 2)
                    ->where('platform_fees.withdrawals_count', 0)
            )
        );
    }

    public function test_merchant_show_platform_fees_split_entries_and_withdrawals(): void
    {
        if (! Schema::hasTable('wallet_transactions') || ! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('wallet_transactions or withdrawals');
        }

        $this->withoutVite();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();
        $other = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $other->forceFill(['tenant_id' => $other->id])->save();

        $product = $this->createTestProduct(['tenant_id' => $seller->id]);

        $direct = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 100.00,
            'gateway' => 'efi',
            'payment_method' => 'pix',
            'email' => 'direta@test.com',
        ]);
        WalletTransaction::create([
            'tenant_id' => $seller->id,
            'order_id' => $direct->id,
            'bucket' => 'pix',
            'type' => WalletTransaction::TYPE_CREDIT_SALE,
            'amount_gross' => 100.00,
            'amount_fee' => 5.00,
            'amount_net' => 95.00,
        ]);

        $settled = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 200.00,
            'gateway' => 'efi',
            'payment_method' => 'pix',
            'email' => 'liquidada@test.com',
        ]);
        $pending = WalletTransaction::create([
            'tenant_id' => $seller->id,
            'order_id' => $settled->id,
            'bucket' => 'pix',
            'type' => WalletTransaction::TYPE_CREDIT_SALE_PENDING,
            'amount_gross' => 200.00,
            'amount_fee' => 8.00,
            'amount_net' => 192.00,
        ]);
        WalletTransaction::create([
            'tenant_id' => $seller->id,
            'order_id' => $settled->id,
            'bucket' => 'pix',
            'type' => WalletTransaction::TYPE_CREDIT_SALE,
            'amount_gross' => 200.00,
            'amount_fee' => 8.00,
            'amount_net' => 192.00,
            'meta' => ['from_pending_wallet_transaction_id' => $pending->id],
        ]);

        $this->withdrawal($seller, 2.00, MerchantWithdrawalService::STATUS_PAID);
        $this->withdrawal($seller, 1.00, MerchantWithdrawalService::STATUS_PENDING);
        $this->withdrawal($seller, 0.50, MerchantWithdrawalService::STATUS_PROCESSING);
        $this->withdrawal($seller, 50.00, MerchantWithdrawalService::STATUS_FAILED);
        $this->withdrawal($seller, 40.00, MerchantWithdrawalService::STATUS_REJECTED);

        $otherProduct = $this->createTestProduct(['tenant_id' => $other->id]);
        $otherOrder = Order::create([
            'tenant_id' => $other->id,
            'user_id' => $other->id,
            'product_id' => $otherProduct->id,
            'status' => 'completed',
            'amount' => 80.00,
            'gateway' => 'efi',
            'payment_method' => 'pix',
            'email' => 'outro@test.com',
        ]);
        WalletTransaction::create([
            'tenant_id' => $other->id,
            'order_id' => $otherOrder->id,
            'bucket' => 'pix',
            'type' => WalletTransaction::TYPE_CREDIT_SALE,
            'amount_gross' => 80.00,
            'amount_fee' => 9.00,
            'amount_net' => 71.00,
        ]);
        $this->withdrawal($other, 7.00, MerchantWithdrawalService::STATUS_PAID);

        $this->actingAs($admin)
            ->get(route('plataforma.usuarios.show', $seller))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Platform/Users/Show')
                ->where('platform_fees.entry_fees', 13)
                ->where('platform_fees.withdrawal_fees', 3.5)
                ->where('platform_fees.total_fees', 16.5)
                ->where('platform_fees.sales_count', 2)
                ->where('platform_fees.withdrawals_count', 3)
            );
    }

    private function withdrawal(User $seller, float $fee, string $status): void
    {
        Withdrawal::query()->create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'amount' => 100,
            'fee_amount' => $fee,
            'net_amount' => round(100 - $fee, 2),
            'bucket' => 'pix',
            'status' => $status,
            'currency' => 'BRL',
        ]);
    }
}
