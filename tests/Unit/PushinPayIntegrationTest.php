<?php

namespace Tests\Unit;

use App\Gateways\PushinPay\PushinPayDriver;
use App\Models\SubscriptionPlan;
use App\Services\Platform\AcquirerWalletBalanceService;
use App\Services\PushinPayPixRecorrenteService;
use App\Support\GatewayApiCredentials;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PushinPayIntegrationTest extends TestCase
{
    public function test_credentials_accept_api_token(): void
    {
        $this->assertTrue(GatewayApiCredentials::isReadyForGateway('pushinpay', [
            'api_token' => 'tok',
        ]));
        $this->assertFalse(GatewayApiCredentials::isReadyForGateway('pushinpay', [
            'api_key' => '',
        ]));
    }

    public function test_frequency_matches_pushinpay_documentation(): void
    {
        $this->assertSame(1, PushinPayPixRecorrenteService::intervalToFrequency(SubscriptionPlan::INTERVAL_WEEKLY));
        $this->assertSame(2, PushinPayPixRecorrenteService::intervalToFrequency(SubscriptionPlan::INTERVAL_MONTHLY));
        $this->assertSame(6, PushinPayPixRecorrenteService::intervalToFrequency(SubscriptionPlan::INTERVAL_QUARTERLY));
        $this->assertSame(3, PushinPayPixRecorrenteService::intervalToFrequency(SubscriptionPlan::INTERVAL_SEMI_ANNUAL));
        $this->assertSame(4, PushinPayPixRecorrenteService::intervalToFrequency(SubscriptionPlan::INTERVAL_ANNUAL));
    }

    public function test_lifetime_plan_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PushinPayPixRecorrenteService::intervalToFrequency(SubscriptionPlan::INTERVAL_LIFETIME);
    }

    public function test_phone_uses_the_buyer_number(): void
    {
        $this->assertSame('+5511988887777', PushinPayPixRecorrenteService::phoneForApi('(11) 98888-7777'));
        $this->assertNull(PushinPayPixRecorrenteService::phoneForApi(''));
    }

    public function test_balance_amount_is_converted_from_cents(): void
    {
        $reais = (new AcquirerWalletBalanceService)->parsePushinPayAvailable([
            'amount' => 65439,
            'blocked_balance' => '3634',
        ]);

        $this->assertSame(654.39, $reais);
    }

    public function test_status_lookup_is_cached_for_one_minute(): void
    {
        Cache::flush();
        Http::fake([
            'api.pushinpay.com.br/api/transactions/tx-1' => Http::response(['status' => 'paid'], 200),
        ]);

        $driver = new PushinPayDriver;
        $credentials = ['api_token' => 'tok', 'sandbox' => false];
        $this->assertSame('paid', $driver->getTransactionStatus('tx-1', $credentials));
        $this->assertSame('paid', $driver->getTransactionStatus('tx-1', $credentials));

        Http::assertSentCount(1);
    }

    public function test_pix_below_minimum_is_rejected(): void
    {
        Http::fake();
        $driver = new PushinPayDriver;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('0,50');
        $driver->createPixPayment(
            ['api_token' => 'tok'],
            0.10,
            ['name' => 'A', 'document' => '12345678901', 'email' => 'a@b.com'],
            '1',
            'https://example.com/hook'
        );
    }

    public function test_refund_posts_to_the_transaction_endpoint(): void
    {
        Http::fake([
            'api.pushinpay.com.br/api/transactions/tx-9/refund' => Http::response(['status' => 'canceled'], 200),
        ]);

        $result = (new PushinPayDriver)->refundTransaction(
            ['api_token' => 'tok'],
            'tx-9',
            10.0,
            '42'
        );

        $this->assertTrue($result['success']);
        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/transactions/tx-9/refund');
        });
    }
}
