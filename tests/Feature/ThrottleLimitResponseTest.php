<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Http\Responses\ThrottleLimitResponse;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ThrottleLimitResponseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
            ValidateCsrfToken::class,
        ]);

        Route::middleware('web')->post('/__throttle-inertia', fn () => response('ok'))->middleware('throttle:1,1');
        Route::middleware('web')->post('/__throttle-json', fn () => response('ok'))->middleware('throttle:1,1');
        Route::middleware('web')->post('/__throttle-web', fn () => response('ok'))->middleware('throttle:1,1');
        Route::middleware('web')->post('/__throttle-cf', fn () => response('ok'))->middleware('throttle:1,1');
        Route::middleware('api')->post('/api/__throttle-api', fn () => response()->json(['ok' => true]))->middleware('throttle:1,1');
        Route::middleware('web')->get('/__client-ip', fn (Request $request) => response()->json([
            'ip' => $request->ip(),
        ]));
    }

    public function test_inertia_request_receives_429_page_instead_of_plain_json(): void
    {
        $headers = [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'text/html, application/xhtml+xml',
        ];

        $this->withHeaders($headers)->post('/__throttle-inertia')->assertOk();

        $limited = $this->withHeaders($headers)->post('/__throttle-inertia');

        $limited->assertStatus(429);
        $limited->assertHeader('X-Inertia', 'true');
        $this->assertNotSame('', (string) $limited->headers->get('Retry-After'));
        $limited->assertJsonPath('component', 'Errors/TooManyRequests');
        $limited->assertJsonPath('props.message', ThrottleLimitResponse::MESSAGE);
        $this->assertIsNumeric($limited->json('props.retry_after'));
        $this->assertNotSame(
            ['message' => ThrottleLimitResponse::MESSAGE],
            $limited->json()
        );
    }

    public function test_inertia_fingerprint_without_x_inertia_header_is_not_plain_json(): void
    {
        $headers = [
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'text/html, application/xhtml+xml',
        ];

        $this->withHeaders($headers)->post('/__throttle-inertia')->assertOk();

        $limited = $this->withHeaders($headers)->post('/__throttle-inertia');

        $limited->assertStatus(429);
        $limited->assertHeader('X-Inertia', 'true');
        $limited->assertJsonPath('component', 'Errors/TooManyRequests');
    }

    public function test_json_and_api_requests_keep_plain_429_json(): void
    {
        $this->postJson('/__throttle-json')->assertOk();

        $json = $this->postJson('/__throttle-json');
        $json->assertStatus(429);
        $json->assertExactJson(['message' => ThrottleLimitResponse::MESSAGE]);
        $json->assertHeaderMissing('X-Inertia');
        $this->assertNotSame('', (string) $json->headers->get('Retry-After'));

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
            ->postJson('/api/__throttle-api')
            ->assertOk();

        $api = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
            ->postJson('/api/__throttle-api');
        $api->assertStatus(429);
        $api->assertExactJson(['message' => ThrottleLimitResponse::MESSAGE]);
        $api->assertHeaderMissing('X-Inertia');
        $this->assertNotSame('', (string) $api->headers->get('Retry-After'));
    }

    public function test_document_post_redirects_back_with_flash_error(): void
    {
        $this->from('/login')->post('/__throttle-web')->assertOk();

        $limited = $this->from('/login')->post('/__throttle-web');

        $limited->assertRedirect('/login');
        $limited->assertSessionHas('error', ThrottleLimitResponse::MESSAGE);
        $this->assertNotSame('', (string) $limited->headers->get('Retry-After'));
    }

    public function test_cloudflare_visitors_do_not_share_a_rate_limit_bucket(): void
    {
        $first = $this->call('POST', '/__throttle-cf', [], [], [], $this->cloudflareServer('201.10.0.1', 'application/json'));
        $again = $this->call('POST', '/__throttle-cf', [], [], [], $this->cloudflareServer('201.10.0.1', 'application/json'));
        $other = $this->call('POST', '/__throttle-cf', [], [], [], $this->cloudflareServer('201.10.0.2', 'application/json'));

        $first->assertOk();
        $again->assertStatus(429);
        $other->assertOk();
    }

    public function test_spoofed_cloudflare_header_from_untrusted_peer_does_not_change_client_ip(): void
    {
        $seen = $this->call('GET', '/__client-ip', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.50',
            'HTTP_X_FORWARDED_FOR' => '104.16.1.1',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.8',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $seen->assertOk();
        $seen->assertJsonPath('ip', '203.0.113.50');

        $first = $this->call('POST', '/__throttle-cf', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.77',
            'HTTP_X_FORWARDED_FOR' => '104.16.1.1',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.1',
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $rotated = $this->call('POST', '/__throttle-cf', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.77',
            'HTTP_X_FORWARDED_FOR' => '104.16.1.1',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.2',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $first->assertOk();
        $rotated->assertStatus(429);
    }

    /**
     * @return array<string, string>
     */
    private function cloudflareServer(string $clientIp, string $accept): array
    {
        return [
            'REMOTE_ADDR' => '172.18.0.8',
            'HTTP_X_FORWARDED_FOR' => '104.16.1.1',
            'HTTP_CF_CONNECTING_IP' => $clientIp,
            'HTTP_ACCEPT' => $accept,
        ];
    }
}
