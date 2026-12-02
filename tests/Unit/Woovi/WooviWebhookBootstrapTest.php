<?php

namespace Tests\Unit\Woovi;

use App\Services\Woovi\WooviWebhookBootstrapService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WooviWebhookBootstrapTest extends TestCase
{
    public function test_creates_every_event_with_the_same_secret(): void
    {
        config(['getfy.webhook_public_url' => 'https://pay.exemplo.com']);

        $posts = [];
        Http::fake(function ($request) use (&$posts) {
            if ($request->method() === 'GET') {
                return Http::response(['webhooks' => []], 200);
            }
            $posts[] = $request->data();

            return Http::response(['webhook' => ['id' => 'wh']], 200);
        });

        $boot = app(WooviWebhookBootstrapService::class)->bootstrap([
            'app_id' => 'app-1',
            'webhook_secret' => 'senha-unica',
        ]);

        $this->assertSame(count(WooviWebhookBootstrapService::EVENTS), $boot['created']);
        $this->assertSame('senha-unica', $boot['credentials']['webhook_secret']);
        $this->assertNull($boot['warning']);

        $events = array_map(fn (array $body) => $body['webhook']['event'], $posts);
        $this->assertEqualsCanonicalizing(WooviWebhookBootstrapService::EVENTS, $events);
        foreach ($posts as $body) {
            $this->assertSame('senha-unica', $body['webhook']['authorization']);
            $this->assertSame('https://pay.exemplo.com/webhooks/gateways/woovi', $body['webhook']['url']);
            $this->assertTrue($body['webhook']['isActive']);
        }
    }

    public function test_skips_existing_event_and_reuses_its_authorization(): void
    {
        config(['getfy.webhook_public_url' => 'https://pay.exemplo.com']);

        $posts = [];
        Http::fake(function ($request) use (&$posts) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'webhooks' => [[
                        'event' => 'OPENPIX:CHARGE_COMPLETED',
                        'url' => 'https://pay.exemplo.com/webhooks/gateways/woovi',
                        'authorization' => 'ja-existente',
                    ]],
                ], 200);
            }
            $posts[] = $request->data();

            return Http::response(['webhook' => ['id' => 'wh']], 200);
        });

        $boot = app(WooviWebhookBootstrapService::class)->bootstrap([
            'app_id' => 'app-1',
        ]);

        $this->assertSame(count(WooviWebhookBootstrapService::EVENTS) - 1, $boot['created']);
        $this->assertSame('ja-existente', $boot['credentials']['webhook_secret']);
        $this->assertNull($boot['warning']);
        foreach ($posts as $body) {
            $this->assertSame('ja-existente', $body['webhook']['authorization']);
            $this->assertNotSame('OPENPIX:CHARGE_COMPLETED', $body['webhook']['event']);
        }
    }

    public function test_does_not_call_woovi_when_the_public_url_is_local(): void
    {
        config([
            'getfy.webhook_public_url' => 'http://localhost',
            'app.url' => 'http://localhost',
        ]);
        Http::fake();

        $boot = app(WooviWebhookBootstrapService::class)->bootstrap([
            'app_id' => 'app-1',
        ]);

        $this->assertSame(0, $boot['created']);
        $this->assertNotNull($boot['warning']);
        Http::assertNothingSent();
    }
}
