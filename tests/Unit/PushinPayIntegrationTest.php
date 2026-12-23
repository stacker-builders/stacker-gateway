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

    public function test_refresh_status_lookup_bypasses_pending_cache(): void
    {
        Cache::flush();
        Http::fake([
            'api.pushinpay.com.br/api/transactions/tx-2' => Http::sequence()
                ->push(['status' => 'pending'], 200)
                ->push(['status' => 'paid'], 200),
        ]);

        $driver = new PushinPayDriver;
        $credentials = ['api_token' => 'tok', 'sandbox' => false];
        $this->assertSame('pending', $driver->getTransactionStatus('tx-2', $credentials));
        $this->assertSame('pending', $driver->getTransactionStatus('tx-2', $credentials));
        $this->assertSame('paid', $driver->refreshTransactionStatus('tx-2', $credentials));
        $this->assertSame('paid', $driver->getTransactionStatus('tx-2', $credentials));

        Http::assertSentCount(2);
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

    public function test_med_defense_posts_to_the_infraction_endpoint(): void
    {
        Http::fake([
            'api.pushinpay.com.br/api/infractions/210246/med' => Http::response(['success' => true], 200),
        ]);

        $raw = (new PushinPayDriver)->submitInfractionDefense(
            ['api_token' => 'tok'],
            '210246',
            'Cliente recebeu o acesso.'
        );

        $this->assertTrue($raw['success']);
        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/infractions/210246/med')
                && $request['defense'] === 'Cliente recebeu o acesso.';
        });
    }

    public function test_cash_out_posts_national_registration_payload(): void
    {
        Http::fake([
            'api.pushinpay.com.br/api/pix/cashOut' => Http::response([
                'id' => 'cashout-1',
                'status' => 'created',
                'value' => 5000,
            ], 200),
        ]);

        $result = (new PushinPayDriver)->createCashOut(
            ['api_token' => 'tok'],
            5000,
            '123.456.789-00',
            '12345678900',
            'https://example.com/webhooks/gateways/pushinpay'
        );

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['pending']);
        $this->assertSame('cashout-1', $result['transaction_id']);
        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/pix/cashOut')
                && $request['value'] === 5000
                && $request['pix_key_type'] === 'national_registration'
                && $request['pix_key'] === '12345678900'
                && $request['receiver_national_registration'] === '12345678900';
        });
    }

    public function test_cash_out_below_minimum_is_rejected(): void
    {
        Http::fake();

        $result = (new PushinPayDriver)->createCashOut(
            ['api_token' => 'tok'],
            50,
            '12345678900',
            '12345678900',
            'https://example.com/hook'
        );

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('1,00', (string) ($result['error'] ?? ''));
        Http::assertNothingSent();
    }

    public function test_find_infraction_matches_transaction_endpoint(): void
    {
        Http::fake([
            'api.pushinpay.com.br/api/transactions/tx-med-1/infraction' => Http::response([
                'id' => 218273,
                'transaction_id' => 'tx-med-1',
                'status' => 8,
            ], 200),
        ]);

        $found = (new PushinPayDriver)->findInfraction(
            ['api_token' => 'tok'],
            '218273',
            'tx-med-1'
        );

        $this->assertIsArray($found);
        $this->assertSame(218273, $found['id']);
        Http::assertSentCount(1);
    }
}
