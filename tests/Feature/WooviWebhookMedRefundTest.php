<?php

namespace Tests\Feature;

use App\Models\GatewayCredential;
use App\Models\MedDispute;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WooviWebhookMedRefundTest extends TestCase
{
    private string $secret = 'woovi-whsec-med';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake([
            'https://api.woovi.com/*' => Http::response(['error' => 'not found'], 404),
            'https://api.woovi-sandbox.com/*' => Http::response(['error' => 'not found'], 404),
        ]);
    }

    protected function tearDown(): void
    {
        GatewayCredential::query()->where('gateway_slug', 'woovi')->delete();
        parent::tearDown();
    }

    public function test_dispute_created_marks_order_and_stores_med(): void
    {
        if (! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('med_disputes table');
        }

        $order = $this->paidOrder('E2EMED1');

        $this->postSignedWooviWebhook($this->dispute('OPENPIX:DISPUTE_CREATED', 'E2EMED1'), $this->secret)
            ->assertOk()
            ->assertJson(['received' => true]);

        $this->assertSame('disputed', $order->fresh()->status);
        $this->assertDatabaseHas('med_disputes', [
            'order_id' => $order->id,
            'cajupay_dispute_id' => 'woovi:E2EMED1',
            'status' => MedDispute::STATUS_OPEN,
            'reason' => 'Golpe',
        ]);
    }

    public function test_dispute_accepted_refunds_the_order(): void
    {
        if (! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('med_disputes table');
        }

        $order = $this->paidOrder('E2EMED2');
        $this->postSignedWooviWebhook($this->dispute('OPENPIX:DISPUTE_CREATED', 'E2EMED2'), $this->secret);
        $this->postSignedWooviWebhook($this->dispute('OPENPIX:DISPUTE_ACCEPTED', 'E2EMED2'), $this->secret)
            ->assertOk();

        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertDatabaseHas('med_disputes', [
            'order_id' => $order->id,
            'status' => MedDispute::STATUS_RESOLVED_LOST,
            'outcome' => 'lost',
        ]);
    }

    public function test_dispute_rejected_releases_the_order(): void
    {
        if (! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('med_disputes table');
        }

        $order = $this->paidOrder('E2EMED3');
        $this->postSignedWooviWebhook($this->dispute('OPENPIX:DISPUTE_CREATED', 'E2EMED3'), $this->secret);
        $this->postSignedWooviWebhook($this->dispute('OPENPIX:DISPUTE_REJECTED', 'E2EMED3'), $this->secret)
            ->assertOk();

        $this->assertSame('completed', $order->fresh()->status);
        $this->assertDatabaseHas('med_disputes', [
            'order_id' => $order->id,
            'status' => MedDispute::STATUS_RESOLVED_WON,
            'outcome' => 'won',
        ]);
    }

    public function test_refund_sent_confirmed_refunds_by_end_to_end_id(): void
    {
        $order = $this->paidOrder('E2EREFUND1');

        $this->postSignedWooviWebhook([
            'event' => 'PIX_TRANSACTION_REFUND_SENT_CONFIRMED',
            'refundTransaction' => [
                'endToEndId' => 'DREFUND1',
                'status' => 'CONFIRMED',
                'partial' => false,
                'value' => 1000,
            ],
            'originalTransaction' => [
                'endToEndId' => 'E2EREFUND1',
            ],
        ], $this->secret)->assertOk()->assertJson(['received' => true]);

        $this->assertSame('refunded', $order->fresh()->status);
    }

    public function test_partial_refund_does_not_mark_the_whole_order(): void
    {
        $order = $this->paidOrder('E2EREFUND2');

        $this->postSignedWooviWebhook([
            'event' => 'PIX_TRANSACTION_REFUND_SENT_CONFIRMED',
            'refundTransaction' => [
                'partial' => true,
                'value' => 100,
            ],
            'originalTransaction' => [
                'endToEndId' => 'E2EREFUND2',
            ],
        ], $this->secret)->assertOk()->assertJson(['ignored' => true]);

        $fresh = $order->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertTrue($fresh->metadata['woovi_refund_partial'] ?? false);
    }

    public function test_refund_rejected_keeps_completed_order(): void
    {
        $order = $this->paidOrder('E2EREFUND3');

        $this->postSignedWooviWebhook([
            'event' => 'PIX_TRANSACTION_REFUND_SENT_REJECTED',
            'error' => 'saldo insuficiente',
            'originalTransaction' => [
                'endToEndId' => 'E2EREFUND3',
            ],
        ], $this->secret)->assertOk();

        $fresh = $order->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame('rejected', $fresh->metadata['woovi_refund_status'] ?? null);
    }

    public function test_dispute_finds_older_order_through_transaction_lookup(): void
    {
        if (! Schema::hasTable('med_disputes')) {
            $this->markTestSkipped('med_disputes table');
        }

        $this->seedSecret();
        $user = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createTestProduct(['tenant_id' => 1]);
        $order = Order::create([
            'tenant_id' => 1,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 10,
            'email' => 'buyer@test.com',
            'gateway' => 'woovi',
            'gateway_id' => 'woovi-charge-old',
        ]);

        Http::fake([
            'https://api.woovi.com/api/v1/transaction/*' => Http::response([
                'transaction' => [
                    'endToEndId' => 'E2EOLD1',
                    'charge' => [
                        'transactionID' => 'woovi-charge-old',
                    ],
                ],
            ], 200),
        ]);

        $this->postSignedWooviWebhook($this->dispute('OPENPIX:DISPUTE_CREATED', 'E2EOLD1'), $this->secret)
            ->assertOk()
            ->assertJson(['received' => true]);

        $fresh = $order->fresh();
        $this->assertSame('disputed', $fresh->status);
        $this->assertSame('E2EOLD1', $fresh->metadata['woovi_end_to_end_id'] ?? null);
    }

    public function test_unknown_dispute_is_acknowledged(): void
    {
        $this->seedSecret();

        $this->postSignedWooviWebhook($this->dispute('OPENPIX:DISPUTE_CREATED', 'E2EUNKNOWN'), $this->secret)
            ->assertOk()
            ->assertJson(['ignored' => true]);
    }

    public function test_dispute_with_wrong_secret_is_unauthorized(): void
    {
        $this->paidOrder('E2EMED4');

        $this->postSignedWooviWebhook($this->dispute('OPENPIX:DISPUTE_CREATED', 'E2EMED4'), 'wrong-secret')
            ->assertUnauthorized();
    }

    private function paidOrder(string $endToEndId): Order
    {
        $this->seedSecret();
        $user = User::factory()->create(['tenant_id' => 1]);
        $product = $this->createTestProduct(['tenant_id' => 1]);

        return Order::create([
            'tenant_id' => 1,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'completed',
            'amount' => 10,
            'email' => 'buyer@test.com',
            'gateway' => 'woovi',
            'gateway_id' => 'charge-'.$endToEndId,
            'metadata' => [
                'woovi_end_to_end_id' => $endToEndId,
                'end_to_end_id' => $endToEndId,
            ],
        ]);
    }

    private function seedSecret(): void
    {
        $cred = GatewayCredential::query()->firstOrNew([
            'tenant_id' => null,
            'gateway_slug' => 'woovi',
        ]);
        $cred->is_connected = true;
        $cred->setEncryptedCredentials([
            'app_id' => 'test-app-id',
            'webhook_secret' => $this->secret,
        ]);
        $cred->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function dispute(string $event, string $endToEndId): array
    {
        return [
            'event' => $event,
            'dispute' => [
                'status' => 'OPEN',
                'endToEndId' => $endToEndId,
                'value' => 1000,
                'disputeReason' => 'Golpe',
            ],
        ];
    }
}
