<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\MedDispute;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SellerDashboardMedAlertTest extends TestCase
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

    public function test_dashboard_reports_open_med_awaiting_defense_or_resolution(): void
    {
        $seller = $this->infoprodutor();
        $this->openDispute($seller, MedDispute::STATUS_OPEN);
        $this->openDispute($seller, MedDispute::STATUS_DEFENSE_SUBMITTED);

        $this->actingAs($seller)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Index')
                ->where('med_open_count', 2)
            );
    }

    public function test_dashboard_hides_alert_count_when_meds_are_resolved(): void
    {
        $seller = $this->infoprodutor();
        $dispute = $this->openDispute($seller, MedDispute::STATUS_OPEN);
        $dispute->update(['status' => MedDispute::STATUS_RESOLVED_WON]);

        $this->actingAs($seller)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Index')
                ->where('med_open_count', 0)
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

    private function openDispute(User $seller, string $status): MedDispute
    {
        $product = $this->createTestProduct(['tenant_id' => $seller->id]);
        $order = Order::create([
            'tenant_id' => $seller->id,
            'user_id' => $seller->id,
            'product_id' => $product->id,
            'status' => 'disputed',
            'amount' => 19.90,
            'email' => 'cliente-med@example.com',
            'payment_method' => 'pix',
            'gateway' => 'cajupay',
        ]);

        return MedDispute::create([
            'order_id' => $order->id,
            'tenant_id' => $seller->id,
            'responsible_party' => MedDispute::PARTY_PLATFORM,
            'cajupay_dispute_id' => 'dash-med-'.$order->id,
            'status' => $status,
            'amount_cents' => 1990,
            'opened_at' => now(),
        ]);
    }
}
