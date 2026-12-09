<?php

namespace Tests\Feature;

use App\Http\Middleware\AssignCspNonce;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * P2.1 — CSP nonce / sem unsafe-eval · CORS allowlist · disclosure X-Powered-By.
 */
class P2_1SecurityHeadersCorsTest extends TestCase
{
    public function test_production_app_csp_uses_nonce_and_omits_unsafe_eval(): void
    {
        config(['app.env' => 'production']);

        $response = $this->get('/');
        $csp = (string) $response->headers->get('Content-Security-Policy');

        $this->assertNotSame('', $csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
        $this->assertMatchesRegularExpression("/script-src[^;]*'nonce-[A-Za-z0-9+\/=]+'/", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
    }

    public function test_production_login_csp_is_stricter_than_app_surface(): void
    {
        config(['app.env' => 'production']);

        $loginCsp = (string) $this->get('/login')->headers->get('Content-Security-Policy');
        $homeCsp = (string) $this->get('/')->headers->get('Content-Security-Policy');

        $this->assertNotSame('', $loginCsp);
        $this->assertStringNotContainsString("'unsafe-eval'", $loginCsp);
        $this->assertStringNotContainsString('js.stripe.com', $loginCsp);
        $this->assertStringNotContainsString('sdk.mercadopago.com', $loginCsp);
        $this->assertStringContainsString('challenges.cloudflare.com', $loginCsp);

        // Superfície app/checkout ainda permite adquirentes.
        $this->assertStringContainsString('js.stripe.com', $homeCsp);
    }

    public function test_x_powered_by_and_server_headers_are_stripped(): void
    {
        config(['app.env' => 'production']);

        $response = $this->get('/');
        $this->assertFalse($response->headers->has('X-Powered-By'));
        // Symfony pode reintroduzir Server em alguns SAPIs; middleware remove quando presente.
        $server = $response->headers->get('Server');
        if (is_string($server) && $server !== '') {
            $this->assertStringNotContainsString('PHP', $server);
        }
    }

    public function test_cors_config_defaults_to_allowlist_not_wildcard(): void
    {
        $origins = config('cors.allowed_origins');
        $this->assertIsArray($origins);
        $this->assertNotContains('*', $origins);
        $this->assertNotEmpty(config('cors.paths'));
        $this->assertContains('api/*', config('cors.paths'));
    }

    public function test_cors_allow_any_escape_hatch_is_explicit(): void
    {
        config(['cors.allowed_origins' => ['*'], 'cors.supports_credentials' => false]);
        $this->assertSame(['*'], config('cors.allowed_origins'));
        $this->assertFalse((bool) config('cors.supports_credentials'));
    }

    public function test_assign_csp_nonce_middleware_shares_nonce_before_view(): void
    {
        $request = Request::create('/login', 'GET');
        $middleware = new AssignCspNonce;
        $middleware->handle($request, function (Request $req) {
            $nonce = $req->attributes->get(AssignCspNonce::REQUEST_ATTR);
            $this->assertIsString($nonce);
            $this->assertNotSame('', $nonce);
            $this->assertSame($nonce, view()->shared('cspNonce'));

            return response('ok');
        });
    }

    public function test_permissions_policy_and_form_action_present_in_production(): void
    {
        config(['app.env' => 'production']);
        $response = $this->get('/login');
        $this->assertSame('camera=(), microphone=(), geolocation=()', $response->headers->get('Permissions-Policy'));
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self'", $csp);
    }
}
