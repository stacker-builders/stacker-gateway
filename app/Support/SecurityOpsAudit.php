<?php

namespace App\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Throwable;

/**
 * P2.6 / R2-34 — inventário verificável de antiabuso + defaults operacionais.
 * Não altera ambiente; só reporta. Itens "ops" exigem ação do operador WL.
 */
final class SecurityOpsAudit
{
    /** @var array<string, array{surface: string, notes: string}> */
    private const SURFACES = [
        'login' => ['surface' => 'POST /login (+ 2FA / plataforma)', 'notes' => 'P2.2 multi-bucket IP+email'],
        'password-reset' => ['surface' => 'POST /esqueci-senha', 'notes' => 'por IP e e-mail/hora'],
        'registration-store' => ['surface' => 'POST /cadastro', 'notes' => 'burst/hora/dia por IP'],
        'registration-validate' => ['surface' => 'POST /cadastro/validar-*', 'notes' => 'P1.4; NFC via NormalizedEmail'],
        'email-verification-resend' => ['surface' => 'reenvio verificação', 'notes' => 'named limiter'],
        'platform-pin-reset' => ['surface' => 'PIN plataforma', 'notes' => 'named limiter'],
        'api' => ['surface' => 'API autenticada', 'notes' => 'named limiter'],
        'api-withdrawals' => ['surface' => 'API saques', 'notes' => 'named limiter'],
        'mcp' => ['surface' => 'MCP', 'notes' => 'named limiter'],
        'mcp-oauth' => ['surface' => 'MCP OAuth', 'notes' => 'named limiter'],
        'checkout-coupon' => ['surface' => 'POST /checkout/validate-coupon', 'notes' => 'named limiter'],
        'checkout-track' => ['surface' => 'POST track checkout', 'notes' => 'named limiter'],
        'checkout-pay' => ['surface' => 'POST /checkout pay', 'notes' => 'named limiter'],
        'checkout-pix' => ['surface' => 'POST /checkout pix', 'notes' => 'named limiter'],
        'checkout-card' => ['surface' => 'POST /checkout card', 'notes' => 'named limiter'],
        'checkout-pix-email' => ['surface' => 'checkout pix e-mail', 'notes' => 'named limiter'],
        'checkout-cajupay-session' => ['surface' => 'CajuPay session', 'notes' => 'named limiter'],
        'checkout-cajupay-confirm' => ['surface' => 'CajuPay confirm', 'notes' => 'named limiter'],
        'checkout-shipping-quote' => ['surface' => 'frete checkout', 'notes' => 'named limiter'],
        'checkout-pixel' => ['surface' => 'POST /checkout/pixel/*', 'notes' => 'P2.2 30/min IP'],
        'checkout-thank-you' => ['surface' => 'thank-you', 'notes' => 'posse CST/assinatura P0.1/P1.5'],
        'kyc-upload' => ['surface' => 'POST /kyc/document|/kyc', 'notes' => 'P2.3 + quotas'],
    ];

    /**
     * @return array{
     *   version: string,
     *   antiabuse: list<array{id: string, surface: string, limiter: string, status: string, notes: string}>,
     *   defaults: list<array{id: string, check: string, ok: bool, responsibility: string, detail: string}>,
     *   turnstile: array{login: bool, registration: bool, checkout: bool, keys_configured: bool},
     *   email_canonical: array{column: bool, conflicts: int|null},
     *   summary: array{antiabuse_surfaces: int, defaults_ok: int, defaults_warn: int, limiters_missing: int}
     * }
     */
    public static function report(): array
    {
        $antiabuse = self::antiabuseMap();
        $defaults = self::secureDefaults();
        $turnstile = self::turnstileStatus();
        $emailCanonical = self::emailCanonicalStatus();

        $ok = count(array_filter($defaults, static fn (array $d): bool => $d['ok']));
        $warn = count($defaults) - $ok;
        $missing = count(array_filter($antiabuse, static fn (array $r): bool => $r['status'] === 'missing'));

        return [
            'version' => trim((string) (@file_get_contents(base_path('VERSION')) ?: '')),
            'antiabuse' => $antiabuse,
            'defaults' => $defaults,
            'turnstile' => $turnstile,
            'email_canonical' => $emailCanonical,
            'summary' => [
                'antiabuse_surfaces' => count($antiabuse),
                'defaults_ok' => $ok,
                'defaults_warn' => $warn,
                'limiters_missing' => $missing,
            ],
        ];
    }

    /**
     * @return list<array{id: string, surface: string, limiter: string, status: string, notes: string}>
     */
    private static function antiabuseMap(): array
    {
        $registered = self::registeredLimiterNames();
        $expected = array_keys(self::SURFACES);
        $all = array_values(array_unique(array_merge($expected, $registered)));
        sort($all);

        $rows = [];
        foreach ($all as $name) {
            $meta = self::SURFACES[$name] ?? ['surface' => '(limiter registrado)', 'notes' => 'sem mapa de superfície'];
            $rows[] = [
                'id' => 'R2-34:'.$name,
                'surface' => $meta['surface'],
                'limiter' => $name,
                'status' => in_array($name, $registered, true) ? 'registered' : 'missing',
                'notes' => $meta['notes'],
            ];
        }

        $rows[] = [
            'id' => 'R2-34:webhooks-inbound',
            'surface' => 'POST /webhooks/gateways/*',
            'limiter' => 'throttle:60,1 (rota)',
            'status' => 'registered',
            'notes' => 'financeiro — fora dos named limiters de auth/pixel/KYC',
        ];

        return $rows;
    }

    /**
     * @return list<string>
     */
    private static function registeredLimiterNames(): array
    {
        try {
            $limiter = app(RateLimiter::class);
            $ref = new ReflectionClass($limiter);
            if (! $ref->hasProperty('limiters')) {
                return [];
            }
            $prop = $ref->getProperty('limiters');
            $prop->setAccessible(true);
            /** @var array<string, mixed> $limiters */
            $limiters = $prop->getValue($limiter) ?? [];

            return array_keys($limiters);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array{id: string, check: string, ok: bool, responsibility: string, detail: string}>
     */
    private static function secureDefaults(): array
    {
        $appDebug = (bool) config('app.debug');
        $appEnv = (string) config('app.env');
        $installerEnabled = (bool) config('getfy.installer.enabled', false);
        $appInstalled = filter_var(env('APP_INSTALLED', false), FILTER_VALIDATE_BOOLEAN);
        $trusted = trim((string) env('TRUSTED_PROXIES', ''));
        $cache = (string) config('cache.default');
        $autoMigrate = filter_var(env('APP_AUTO_MIGRATE', false), FILTER_VALIDATE_BOOLEAN);
        $isProdLike = ! in_array($appEnv, ['local', 'testing'], true);

        return [
            [
                'id' => 'APP_DEBUG',
                'check' => 'APP_DEBUG=false em produção',
                'ok' => ! $appDebug || ! $isProdLike,
                'responsibility' => 'operator',
                'detail' => $appDebug ? 'debug LIGADO' : 'debug off',
            ],
            [
                'id' => 'INSTALLER',
                'check' => 'Instalador fechado após install',
                'ok' => ! $appInstalled || ! $installerEnabled,
                'responsibility' => 'operator+app',
                'detail' => sprintf('APP_INSTALLED=%s INSTALLER_ENABLED=%s', $appInstalled ? '1' : '0', $installerEnabled ? '1' : '0'),
            ],
            [
                'id' => 'APP_AUTO_MIGRATE',
                'check' => 'APP_AUTO_MIGRATE=false em produção',
                'ok' => ! $autoMigrate || ! $isProdLike,
                'responsibility' => 'operator',
                'detail' => $autoMigrate ? 'auto-migrate LIGADO' : 'off',
            ],
            [
                'id' => 'TRUSTED_PROXIES',
                'check' => 'TRUSTED_PROXIES definido atrás de proxy',
                'ok' => $trusted !== '' || ! $isProdLike,
                'responsibility' => 'operator',
                'detail' => $trusted === '' ? 'vazio (ok sem proxy; obrigatório atrás de Caddy/CF)' : 'configurado',
            ],
            [
                'id' => 'CACHE_STORE',
                'check' => 'CACHE_STORE=redis em multi-réplica',
                'ok' => $cache === 'redis' || ! $isProdLike,
                'responsibility' => 'operator',
                'detail' => 'cache.default='.$cache,
            ],
            [
                'id' => 'OUTBOUND_SSRF',
                'check' => 'SafeOutboundHttp / WebhookUrlValidator presentes',
                'ok' => class_exists(SafeOutboundHttp::class) && class_exists(WebhookUrlValidator::class),
                'responsibility' => 'app',
                'detail' => 'P2.4',
            ],
            [
                'id' => 'ENV_EXAMPLE_DEBUG',
                'check' => '.env.example APP_DEBUG=false',
                'ok' => self::envExampleDebugOff(),
                'responsibility' => 'app',
                'detail' => 'defaults distribuídos',
            ],
        ];
    }

    private static function envExampleDebugOff(): bool
    {
        $path = base_path('.env.example');
        if (! is_readable($path)) {
            return false;
        }
        $content = (string) file_get_contents($path);

        return (bool) preg_match('/^APP_DEBUG=false\s*$/m', $content);
    }

    /**
     * @return array{login: bool, registration: bool, checkout: bool, keys_configured: bool}
     */
    private static function turnstileStatus(): array
    {
        try {
            return [
                'login' => LoginTurnstileSettings::isRequired(),
                'registration' => RegistrationTurnstileSettings::isRequired(),
                'checkout' => (CheckoutTurnstileSettings::publicConfig()['enabled'] ?? false) === true,
                'keys_configured' => CheckoutTurnstileSettings::keysConfigured(),
            ];
        } catch (Throwable) {
            return [
                'login' => false,
                'registration' => false,
                'checkout' => false,
                'keys_configured' => false,
            ];
        }
    }

    /**
     * @return array{column: bool, conflicts: int|null}
     */
    private static function emailCanonicalStatus(): array
    {
        try {
            if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'email_canonical')) {
                return ['column' => false, 'conflicts' => null];
            }

            $conflicts = (int) \App\Models\User::query()->where('email_canonical_conflict', true)->count();

            return ['column' => true, 'conflicts' => $conflicts];
        } catch (Throwable) {
            return ['column' => false, 'conflicts' => null];
        }
    }
}
