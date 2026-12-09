<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\GatewayCredential;
use App\Models\TenantWallet;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\Payout\PayoutWebhookGuard;
use App\Support\GatewayInboundWebhookAuth;
use App\Support\GatewayWebhookEventDedup;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class P0_2FinancialWebhookSecurityTest extends TestCase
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

    private function seedXpagCredential(string $secret = 'xpag-client-secret'): void
    {
        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'xpag',
        ]);
        $cred->is_connected = true;
        $cred->setEncryptedCredentials([
            'client_id' => 'cid',
            'client_secret' => $secret,
        ]);
        $cred->save();
    }

    private function seedVersellCredential(string $secret = 'versell-whsec'): void
    {
        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'versell',
        ]);
        $cred->is_connected = true;
        $cred->setEncryptedCredentials([
            'webhook_secret' => $secret,
            'cash_out_client_id' => 'cid',
            'cash_out_client_secret' => 'csec',
        ]);
        $cred->save();
    }

    private function seedBspayCredential(?string $webhookSecret = null): void
    {
        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'bspay',
        ]);
        $cred->is_connected = true;
        $payload = [
            'client_id' => 'id',
            'client_secret' => 'secret',
        ];
        if ($webhookSecret !== null) {
            $payload['webhook_secret'] = $webhookSecret;
        }
        $cred->setEncryptedCredentials($payload);
        $cred->save();
    }

    private function makeProcessingWithdrawal(string $provider, array $overrides = []): Withdrawal
    {
        $seller = User::factory()->create(['role' => User::ROLE_INFOPRODUTOR]);
        $tenantId = (int) $seller->id;
        $seller->forceFill(['tenant_id' => $tenantId])->save();

        TenantWallet::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            [
                'available_pix' => 0,
                'available_card' => 0,
                'available_boleto' => 0,
                'pending_pix' => 0,
                'pending_card' => 0,
                'pending_boleto' => 0,
                'balance' => 0,
            ]
        );

        return Withdrawal::query()->create(array_merge([
            'tenant_id' => $tenantId,
            'user_id' => $seller->id,
            'amount' => 100,
            'fee_amount' => 0,
            'net_amount' => 100,
            'bucket' => 'pix',
            'status' => 'processing',
            'currency' => 'BRL',
            'payout_provider' => $provider,
            'payout_external_id' => 'EXT-'.Str::upper(Str::random(8)),
        ], $overrides));
    }

    public function test_xpag_cashout_without_signature_is_rejected(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedXpagCredential();
        $w = $this->makeProcessingWithdrawal('xpag', ['payout_external_id' => 'E-X1']);

        $this->postJson('/webhooks/gateways/xpag', [
            'type' => 'cashout',
            'status' => 'failed',
            'e2e' => 'E-X1',
            'currency' => 'BRL',
            'amount' => 100,
        ])->assertUnauthorized();

        $this->assertSame('processing', $w->fresh()->status);
        $this->assertSame(0.0, (float) TenantWallet::query()->where('tenant_id', $w->tenant_id)->value('available_pix'));
    }

    public function test_xpag_cashout_invalid_signature_is_rejected(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedXpagCredential();
        $w = $this->makeProcessingWithdrawal('xpag', ['payout_external_id' => 'E-X2']);
        $body = json_encode([
            'type' => 'cashout',
            'status' => 'failed',
            'e2e' => 'E-X2',
            'currency' => 'BRL',
            'amount' => 100,
        ], JSON_THROW_ON_ERROR);

        $this->call(
            'POST',
            '/webhooks/gateways/xpag',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X-WEBHOOK-SIGNATURE' => 'deadbeef',
            ],
            $body
        )->assertUnauthorized();

        $this->assertSame('processing', $w->fresh()->status);
    }

    public function test_xpag_cashout_authenticated_applies_only_after_api_reconfirm_failed(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedXpagCredential();
        $w = $this->makeProcessingWithdrawal('xpag', ['payout_external_id' => 'E-X3']);

        Http::fake([
            '*/consult-cashout*' => Http::response(['status' => 'failed'], 200),
        ]);

        $payload = [
            'type' => 'cashout',
            'status' => 'failed',
            'e2e' => 'E-X3',
            'currency' => 'BRL',
            'amount' => 100,
            'fail_reason' => 'banco recusou',
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $body, 'xpag-client-secret');

        $this->call(
            'POST',
            '/webhooks/gateways/xpag',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X-WEBHOOK-SIGNATURE' => $sig,
            ],
            $body
        )->assertOk();

        $this->assertSame('failed', $w->fresh()->status);
        $this->assertSame(100.0, (float) TenantWallet::query()->where('tenant_id', $w->tenant_id)->value('available_pix'));
        $this->assertSame(1, WalletTransaction::query()
            ->where('withdrawal_id', $w->id)
            ->where('type', WalletTransaction::TYPE_WITHDRAWAL_REFUND)
            ->count());
    }

    public function test_xpag_duplicate_event_does_not_double_refund(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedXpagCredential();
        $w = $this->makeProcessingWithdrawal('xpag', ['payout_external_id' => 'E-X4']);
        Http::fake([
            '*/consult-cashout*' => Http::response(['status' => 'failed'], 200),
        ]);

        $payload = [
            'type' => 'cashout',
            'status' => 'failed',
            'e2e' => 'E-X4',
            'currency' => 'BRL',
            'amount' => 100,
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $body, 'xpag-client-secret');
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-WEBHOOK-SIGNATURE' => $sig,
        ];

        $this->call('POST', '/webhooks/gateways/xpag', [], [], [], $headers, $body)->assertOk();
        $this->call('POST', '/webhooks/gateways/xpag', [], [], [], $headers, $body)
            ->assertOk()
            ->assertJson(['duplicate' => true]);

        $this->assertSame(1, WalletTransaction::query()
            ->where('withdrawal_id', $w->id)
            ->where('type', WalletTransaction::TYPE_WITHDRAWAL_REFUND)
            ->count());
        $this->assertSame(100.0, (float) TenantWallet::query()->where('tenant_id', $w->tenant_id)->value('available_pix'));
    }

    public function test_xpag_reconfirm_unavailable_is_fail_closed(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedXpagCredential();
        $w = $this->makeProcessingWithdrawal('xpag', ['payout_external_id' => 'E-X5']);
        Http::fake([
            '*/consult-cashout*' => Http::response('down', 503),
        ]);

        $payload = [
            'type' => 'cashout',
            'status' => 'failed',
            'e2e' => 'E-X5',
            'currency' => 'BRL',
            'amount' => 100,
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $body, 'xpag-client-secret');

        $this->call(
            'POST',
            '/webhooks/gateways/xpag',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X-WEBHOOK-SIGNATURE' => $sig],
            $body
        )->assertOk()->assertJson(['applied' => false, 'result' => 'pending']);

        $this->assertSame('processing', $w->fresh()->status);
        $this->assertSame(0.0, (float) TenantWallet::query()->where('tenant_id', $w->tenant_id)->value('available_pix'));
    }

    public function test_xpag_amount_mismatch_is_rejected(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedXpagCredential();
        $w = $this->makeProcessingWithdrawal('xpag', ['payout_external_id' => 'E-X6', 'net_amount' => 50, 'amount' => 50]);
        Http::fake([
            '*/consult-cashout*' => Http::response(['status' => 'failed'], 200),
        ]);

        $payload = [
            'type' => 'cashout',
            'status' => 'failed',
            'e2e' => 'E-X6',
            'currency' => 'BRL',
            'amount' => 999,
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $body, 'xpag-client-secret');

        $this->call(
            'POST',
            '/webhooks/gateways/xpag',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X-WEBHOOK-SIGNATURE' => $sig],
            $body
        )->assertOk()->assertJson(['applied' => false, 'result' => 'rejected']);

        $this->assertSame('processing', $w->fresh()->status);
    }

    public function test_bspay_cashout_without_auth_secret_missing_signature_when_secret_set(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedBspayCredential('bspay-hmac');
        $w = $this->makeProcessingWithdrawal('bspay', ['payout_external_id' => 'B-1']);

        $this->postJson('/webhooks/gateways/bspay', [
            'event' => 'cashout.failed',
            'transaction_id' => 'B-1',
            'data' => [
                'transaction_id' => 'B-1',
                'status' => 'failed',
                'amount' => '100.00',
                'currency' => 'BRL',
            ],
        ], [
            'X-Webhook-Event' => 'cashout.failed',
        ])->assertUnauthorized();

        $this->assertSame('processing', $w->fresh()->status);
    }

    public function test_bspay_cashout_reconfirm_failed_refunds_once(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedBspayCredential();
        $w = $this->makeProcessingWithdrawal('bspay', ['payout_external_id' => 'B-2']);

        Http::fake([
            'https://api.bspay.co/v2/oauth/token' => Http::response([
                'access_token' => 'jwt',
                'expires_in' => 3600,
            ], 200),
            'https://api.bspay.co/v2/account/transactions/list' => Http::response([
                'data' => [['transaction_id' => 'B-2', 'status' => 'failed', 'type' => 'cashout']],
            ], 200),
        ]);

        $this->postJson('/webhooks/gateways/bspay', [
            'event' => 'cashout.failed',
            'transaction_id' => 'B-2',
            'data' => [
                'transaction_id' => 'B-2',
                'external_id' => (string) $w->id,
                'status' => 'failed',
                'amount' => '100.00',
                'currency' => 'BRL',
            ],
        ], [
            'X-Webhook-Event' => 'cashout.failed',
            'X-Webhook-Id' => 'evt_bspay_b2',
        ])->assertOk();

        $this->assertSame('failed', $w->fresh()->status);
        $this->assertSame(100.0, (float) TenantWallet::query()->where('tenant_id', $w->tenant_id)->value('available_pix'));
    }

    public function test_versell_cashout_without_secret_is_rejected(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedVersellCredential();
        $w = $this->makeProcessingWithdrawal('versell', [
            'payout_external_id' => 'E-V1',
            'payout_meta' => ['idempotency_key' => 'WIDEMV1'],
        ]);

        $this->postJson('/webhooks/gateways/versell/cashout', [
            'endToEndId' => 'E-V1',
            'status' => 'FAILED',
        ])->assertUnauthorized();

        $this->assertSame('processing', $w->fresh()->status);
    }

    public function test_versell_unknown_cashout_status_does_not_fail_withdrawal(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $this->seedVersellCredential();
        $w = $this->makeProcessingWithdrawal('versell', [
            'payout_external_id' => 'E-V2',
            'payout_meta' => ['idempotency_key' => 'WIDEMV2'],
        ]);

        $this->postJson('/webhooks/gateways/versell/cashout', [
            'endToEndId' => 'E-V2',
            'status' => '',
        ], [
            'X-Webhook-Secret' => 'versell-whsec',
        ])->assertOk()->assertJson(['ignored' => true]);

        $this->assertSame('processing', $w->fresh()->status);
    }

    public function test_payout_guard_rejects_wrong_provider(): void
    {
        if (! Schema::hasTable('withdrawals')) {
            $this->markTestSkipped('withdrawals');
        }
        $w = $this->makeProcessingWithdrawal('bspay');
        $result = PayoutWebhookGuard::applyConfirmedStatus($w, 'xpag', 'failed', 'x');
        $this->assertSame('rejected', $result['result']);
        $this->assertFalse($result['applied']);
    }

    public function test_dedup_claim_blocks_replay(): void
    {
        $this->assertTrue(GatewayWebhookEventDedup::claim('xpag', 'evt-unique-1'));
        $this->assertFalse(GatewayWebhookEventDedup::claim('xpag', 'evt-unique-1'));
    }

    public function test_auth_helpers_fail_closed_without_credentials(): void
    {
        $req = \Illuminate\Http\Request::create('/webhooks/gateways/xpag', 'POST', [], [], [], [], '{}');
        $this->assertFalse(GatewayInboundWebhookAuth::verifyXpag($req, null));
        $this->assertFalse(GatewayInboundWebhookAuth::verifyVersell($req, null));
    }
}
