<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\User;
use App\Models\Webhook;
use App\Support\WebhookUrlValidator;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * P2.4 — gate de criação/atualização de webhook seller (R2-17) sem HTTP real.
 */
class P2_4WebhookSsrfGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
            ValidateCsrfToken::class,
        ]);
        WebhookUrlValidator::setDnsResolver(static fn (string $host): array => match ($host) {
            'hooks.example.test' => ['203.0.113.20'],
            default => ['127.0.0.1'],
        });
    }

    protected function tearDown(): void
    {
        WebhookUrlValidator::setDnsResolver(null);
        parent::tearDown();
    }

    private function seller(): User
    {
        $seller = User::query()->create([
            'name' => 'Seller SSRF',
            'email' => 'ssrf-'.uniqid('', true).'@example.test',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
            'kyc_status' => User::KYC_APPROVED,
            'account_status' => 'approved',
            'email_verified_at' => now(),
        ]);
        $seller->update(['tenant_id' => $seller->id]);

        return $seller->fresh();
    }

    public function test_store_rejects_metadata_and_private_urls(): void
    {
        $seller = $this->seller();
        $events = [array_key_first(config('webhook_events.events', ['order.completed' => 'x']))];

        $this->actingAs($seller)
            ->postJson('/integracoes/webhooks', [
                'name' => 'ssrf-meta',
                'url' => 'https://169.254.169.254/latest/meta-data/',
                'events' => $events,
                'is_active' => true,
            ])
            ->assertStatus(422);

        $this->actingAs($seller)
            ->postJson('/integracoes/webhooks', [
                'name' => 'ssrf-loop',
                'url' => 'https://127.0.0.1/hook',
                'events' => $events,
                'is_active' => true,
            ])
            ->assertStatus(422);

        $this->assertSame(0, Webhook::query()->where('tenant_id', $seller->id)->count());
    }

    public function test_store_accepts_public_https_and_update_blocks_rebinding_host(): void
    {
        $seller = $this->seller();
        $eventKey = array_key_first(config('webhook_events.events', ['App\\Events\\OrderCompleted' => 'Pedido']));
        $this->assertNotNull($eventKey);

        $created = $this->actingAs($seller)
            ->postJson('/integracoes/webhooks', [
                'name' => 'ok-hook',
                'url' => 'https://hooks.example.test/hook',
                'events' => [$eventKey],
                'is_active' => true,
            ]);
        $created->assertCreated();
        $id = $created->json('webhook.id');
        $this->assertNotNull($id);

        $this->actingAs($seller)
            ->putJson('/integracoes/webhooks/'.$id, [
                'name' => 'ok-hook',
                'url' => 'https://evil-rebind.example.test/hook',
                'events' => [$eventKey],
                'is_active' => true,
            ])
            ->assertStatus(422);

        $webhook = Webhook::query()->find($id);
        $this->assertSame('https://hooks.example.test/hook', $webhook->url);
        $this->assertSame($seller->id, (int) $webhook->tenant_id);
    }

    public function test_cross_tenant_cannot_update_foreign_webhook(): void
    {
        $a = $this->seller();
        $b = $this->seller();
        $eventKey = array_key_first(config('webhook_events.events', []));

        $created = $this->actingAs($a)->postJson('/integracoes/webhooks', [
            'name' => 'a-hook',
            'url' => 'https://hooks.example.test/a',
            'events' => [$eventKey],
            'is_active' => true,
        ])->assertCreated();

        $id = $created->json('webhook.id');

        $this->actingAs($b)->putJson('/integracoes/webhooks/'.$id, [
            'name' => 'hijack',
            'url' => 'https://hooks.example.test/b',
            'events' => [$eventKey],
            'is_active' => true,
        ])->assertNotFound();
    }
}
