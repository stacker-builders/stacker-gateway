<?php

namespace Tests\Feature;

use App\Jobs\Meta\SendMetaTrackingEventJob;
use App\Models\MetaTrackingEvent;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CheckoutConversionPixelsPublicTest extends TestCase
{
    public function test_checkout_html_hides_access_tokens_and_keeps_tiktok_pixel_id(): void
    {
        Queue::fake();

        User::factory()->create(['role' => User::ROLE_INFOPRODUTOR, 'tenant_id' => 1]);

        $product = $this->createTestProduct([
            'checkout_slug' => 'pixeltk',
            'conversion_pixels' => [
                'meta' => [
                    'enabled' => true,
                    'entries' => [
                        ['pixel_id' => '1234567890123', 'access_token' => 'eaasecretcapitokenxyz'],
                    ],
                ],
                'tiktok' => [
                    'enabled' => true,
                    'entries' => [
                        ['pixel_id' => 'DC5KH7RC77U0A5LSRITG', 'access_token' => 'tiktoksecrettokenabc'],
                    ],
                ],
            ],
        ]);

        $response = $this->get('/c/pixeltk?utm_source=tiktok&fbclid=CLICKPUBLIC');
        $response->assertOk();
        $response->assertDontSee('eaasecretcapitokenxyz', false);
        $response->assertDontSee('tiktoksecrettokenabc', false);
        $response->assertSee('DC5KH7RC77U0A5LSRITG', false);
        $response->assertSee('1234567890123', false);

        $stored = $product->fresh()->conversion_pixels;
        $this->assertSame('eaasecretcapitokenxyz', $stored['meta']['entries'][0]['access_token'] ?? null);
        $this->assertSame('DC5KH7RC77U0A5LSRITG', $stored['tiktok']['entries'][0]['pixel_id'] ?? null);

        $this->assertDatabaseHas('meta_tracking_events', [
            'event_name' => 'PageView',
            'pixel_id' => '1234567890123',
        ]);
        $this->assertGreaterThan(0, MetaTrackingEvent::query()->count());
        Queue::assertPushed(SendMetaTrackingEventJob::class);
    }
}
