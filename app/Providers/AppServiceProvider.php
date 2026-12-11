<?php

namespace App\Providers;

use App\Events\BoletoGenerated;
use App\Services\OutboundEmailRecorder;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use App\Events\OrderCancelled;
use App\Events\OrderCompleted;
use App\Events\OrderPending;
use App\Events\OrderRefunded;
use App\Events\OrderRejected;
use App\Events\PixGenerated;
use App\Events\SubscriptionCancelled;
use App\Listeners\CademiEventSubscriber;
use App\Listeners\CancelAsaasPixAutoOnSubscriptionCancelled;
use App\Listeners\CancelPushinPayPixAutoOnSubscriptionCancelled;
use App\Listeners\CancelLinaOpenxPixAutoOnSubscriptionCancelled;
use App\Listeners\CancelVersellPixAutoOnSubscriptionCancelled;
use App\Listeners\CreditTenantWalletOnOrderCompleted;
use App\Listeners\ForgetInertiaSharedCacheOnOrderCompleted;
use App\Listeners\GrantMemberModuleAccessOnOrderCompleted;
use App\Listeners\GrantTelegramAccessOnOrderCompleted;
use App\Listeners\HandleTelegramAccessOnSubscriptionCancelled;
use App\Listeners\RevokeTelegramAccessOnOrderRefunded;
use App\Listeners\RevokeTelegramAccessOnOrderRejected;
use App\Listeners\IncrementCouponUsageOnOrderCompleted;
use App\Listeners\ReleaseCouponReservationOnOrderTerminal;
use App\Listeners\MetaConversionsEventSubscriber;
use App\Listeners\NotifyCoproducersOnOrderCompleted;
use App\Listeners\RecordAffiliateCommissionOnOrderCompleted;
use App\Listeners\RecordAffiliateCommissionOnOrderPending;
use App\Listeners\RecordReferralCommissionOnOrderCompleted;
use App\Listeners\RevokeProductAccessOnOrderRejected;
use App\Listeners\SendAccessEmailOnOrderCompleted;
use App\Listeners\SendPlatformGa4PurchaseOnOrderCompleted;
use App\Listeners\SendApiApplicationWebhookListener;
use App\Listeners\SendPanelPushOnBoletoGenerated;
use App\Listeners\SendPanelPushOnOrderCompleted;
use App\Listeners\SendPanelPushOnPixGenerated;
use App\Listeners\SpedyEventSubscriber;
use App\Listeners\SyncSalesAchievementsOnOrderCompleted;
use App\Listeners\UtmifyEventSubscriber;
use App\Listeners\WebhookEventSubscriber;
use App\Models\Order;
use App\Models\Product;
use App\Models\RefundRequest;
use App\Policies\OrderPolicy;
use App\Policies\ProductPolicy;
use App\Policies\RefundRequestPolicy;
use App\Support\DockerInternalDatabaseConfig;
use App\Support\DockerSetupState;
use App\Support\PublicAppUrl;
use App\Support\Rls\RlsContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // O provider de e-mail do framework é adiado e regrava mail.manager.
        // Registrar primeiro e substituir em seguida mantém o histórico de envios.
        $this->app->register(\Illuminate\Mail\MailServiceProvider::class);
        $this->app->singleton('mail.manager', function ($app) {
            return new \App\Mail\LoggingMailManager($app);
        });
        $this->app->forgetInstance('mail.manager');
        $this->app->forgetInstance('mailer');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(RefundRequest::class, RefundRequestPolicy::class);

        // P3.3 — limpeza de GUCs RLS após jobs (sucesso ou falha), workers persistentes.
        Queue::after(function () {
            RlsContext::clearSession();
        });
        Queue::exceptionOccurred(function () {
            RlsContext::clearSession();
        });

        $this->ensureRuntimeDirectories();
        DockerInternalDatabaseConfig::normalize();
        $this->fallbackRedisToDatabase();
        $this->fallbackInvalidQueueConnectionToSync();
        $this->applyPanelPushConfig();
        $this->bootCloudFolder();
        // Queue/console não têm Host HTTP — força domínio público para route()/url() em e-mails.
        if ($this->app->runningInConsole()) {
            PublicAppUrl::forceRoot();
        }
        if (DockerSetupState::isDocker() && class_exists(\Illuminate\Support\Facades\Vite::class)) {
            \Illuminate\Support\Facades\Vite::useHotFile(storage_path('framework/vite.hot'));
        }

        // P2.2 / R2-19: tetos por IP+e-mail, IP (spray) e e-mail/hora (credential stuffing distribuído).
        // IP = Request::ip() após TrustProxies (TRUSTED_PROXIES / CF / Traefik). Sem proxy confiável, XFF não é honrado.
        RateLimiter::for('login', function (Request $request) {
            $limitsCfg = config('getfy.auth_security.rate_limits', []);
            $perIpEmail = max(1, (int) ($limitsCfg['login_per_minute_ip_email'] ?? 5));
            $perIp = max(1, (int) ($limitsCfg['login_per_minute_ip'] ?? 20));
            $perEmailHour = max(1, (int) ($limitsCfg['login_per_hour_email'] ?? 30));
            $ip = (string) $request->ip();
            $email = strtolower(trim((string) $request->input('email', '')));

            $limits = [
                Limit::perMinute($perIp)->by('login:ip:'.$ip),
            ];
            if ($email !== '') {
                $limits[] = Limit::perMinute($perIpEmail)->by('login:ip-email:'.$ip.'|'.$email);
                $limits[] = Limit::perHour($perEmailHour)->by('login:email:'.$email);
            } else {
                // 2FA / fluxos sem e-mail no body: reforça teto por IP.
                $limits[] = Limit::perMinute($perIpEmail)->by('login:ip-body:'.$ip);
            }

            return $limits;
        });

        RateLimiter::for('platform-pin-reset', function (Request $request) {
            $userId = $request->user()?->id;

            return Limit::perMinutes(30, 3)->by('platform-pin-reset:'.($userId ?? $request->ip()));
        });

        RateLimiter::for('email-verification-resend', function (Request $request) {
            $userId = $request->user()?->id;
            $identity = $userId !== null ? 'user:'.$userId : 'ip:'.$request->ip();

            return [
                Limit::perMinute(3)->by('email-verify-resend:ip:'.$request->ip()),
                Limit::perHour(5)->by('email-verify-resend:'.$identity),
            ];
        });

        RateLimiter::for('registration-store', function (Request $request) {
            $ip = $request->ip();

            return [
                Limit::perMinute(2)->by('registration-store:burst:'.$ip),
                Limit::perHour(3)->by('registration-store:hour:'.$ip),
                Limit::perDay(10)->by('registration-store:day:'.$ip),
            ];
        });

        // P1.4 / R2-18: teto por IP (não por e-mail) — evita bypass por variantes; Turnstile é camada aparte.
        RateLimiter::for('registration-validate', function (Request $request) {
            $ip = $request->ip();

            return [
                Limit::perMinute(8)->by('registration-validate:burst:'.$ip),
                Limit::perHour(40)->by('registration-validate:hour:'.$ip),
            ];
        });

        RateLimiter::for('password-reset', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', '')));
            $limits = [
                Limit::perHour(3)->by('password-reset:ip:'.$request->ip()),
            ];
            if ($email !== '') {
                $limits[] = Limit::perHour(5)->by('password-reset:email:'.$email);
            }

            return $limits;
        });

        RateLimiter::for('api', function (Request $request) {
            $apiKey = $request->attributes->get('api_key');
            $app = $request->attributes->get('api_application');
            $tier = 'legacy';
            if ($apiKey && isset($apiKey->rate_limit_tier)) {
                $tier = (string) $apiKey->rate_limit_tier;
            } elseif ($app && isset($app->rate_limit_tier)) {
                $tier = (string) $app->rate_limit_tier;
            }
            $limits = config('getfy.api.rate_limits', []);
            $perMinute = (int) ($limits[$tier] ?? $limits['legacy'] ?? 120);

            $publicKey = trim((string) $request->header('X-Public-Key', ''));
            if ($publicKey !== '') {
                return Limit::perMinute($perMinute)->by('pk:'.$publicKey);
            }

            if ($app && isset($app->id)) {
                return Limit::perMinute($perMinute)->by('app:'.$app->id);
            }

            return Limit::perMinute(max(60, (int) ($limits['legacy'] ?? 120) / 2))->by($request->ip());
        });

        RateLimiter::for('api-withdrawals', function (Request $request) {
            $perMinute = (int) config('getfy.api.rate_limits.withdrawals_write', 30);
            $app = $request->attributes->get('api_application');
            $key = $app && isset($app->id) ? 'app:'.$app->id : $request->ip();

            return Limit::perMinute($perMinute)->by($key);
        });

        RateLimiter::for('mcp', function (Request $request) {
            $token = (string) ($request->bearerToken() ?: $request->header('X-MCP-Token', ''));
            $identity = $token !== '' ? 'token:'.hash('sha256', $token) : 'ip:'.$request->ip();

            return Limit::perMinute(60)->by('mcp:'.$identity);
        });

        RateLimiter::for('mcp-oauth', function (Request $request) {
            return Limit::perMinute(30)->by('mcp-oauth:'.$request->ip());
        });

        $checkoutLimits = config('getfy.checkout_security.rate_limits', []);

        RateLimiter::for('checkout-pay', function (Request $request) use ($checkoutLimits) {
            $method = strtolower((string) $request->input('payment_method', ''));
            if (in_array($method, ['pix', 'card', 'apple_pay', 'google_pay'], true)) {
                return Limit::none();
            }

            return Limit::perMinute((int) ($checkoutLimits['pay_per_minute'] ?? 20))
                ->by($request->ip());
        });

        RateLimiter::for('checkout-pix', function (Request $request) use ($checkoutLimits) {
            $method = strtolower((string) $request->input('payment_method', ''));
            if ($method !== 'pix') {
                return Limit::none();
            }

            return Limit::perMinute((int) ($checkoutLimits['pix_per_minute'] ?? 5))
                ->by($request->ip());
        });

        RateLimiter::for('checkout-card', function (Request $request) use ($checkoutLimits) {
            $method = strtolower((string) $request->input('payment_method', ''));
            if (! in_array($method, ['card', 'apple_pay', 'google_pay'], true)) {
                return Limit::none();
            }

            return Limit::perMinute((int) ($checkoutLimits['card_per_minute'] ?? 15))
                ->by($request->ip());
        });

        RateLimiter::for('checkout-pix-email', function (Request $request) use ($checkoutLimits) {
            $method = strtolower((string) $request->input('payment_method', ''));
            if ($method !== 'pix') {
                return Limit::none();
            }
            $email = strtolower(trim((string) $request->input('email', '')));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return Limit::none();
            }

            return Limit::perMinutes(10, (int) ($checkoutLimits['pix_email_per_ten_minutes'] ?? 5))
                ->by('pix-email:'.sha1($email));
        });

        RateLimiter::for('checkout-cajupay-session', function (Request $request) use ($checkoutLimits) {
            return Limit::perMinute((int) ($checkoutLimits['cajupay_session_per_minute'] ?? 30))
                ->by($request->ip());
        });

        RateLimiter::for('checkout-cajupay-confirm', function (Request $request) use ($checkoutLimits) {
            return Limit::perMinute((int) ($checkoutLimits['cajupay_confirm_per_minute'] ?? 15))
                ->by($request->ip());
        });

        RateLimiter::for('checkout-track', function (Request $request) use ($checkoutLimits) {
            $token = trim((string) $request->input('session_token', ''));
            $key = $token !== '' ? 'track:'.$token : 'track-ip:'.$request->ip();

            return Limit::perMinute((int) ($checkoutLimits['track_per_minute'] ?? 30))
                ->by($key);
        });

        RateLimiter::for('checkout-coupon', function (Request $request) use ($checkoutLimits) {
            return Limit::perMinute((int) ($checkoutLimits['coupon_per_minute'] ?? 20))
                ->by($request->ip());
        });

        RateLimiter::for('checkout-shipping-quote', function (Request $request) use ($checkoutLimits) {
            return Limit::perMinute((int) ($checkoutLimits['shipping_quote_per_minute'] ?? 30))
                ->by($request->ip());
        });

        RateLimiter::for('checkout-thank-you', function (Request $request) {
            return Limit::perMinute(30)->by('checkout-thank-you:'.$request->ip());
        });

        // P2.2 / R2-31: pixel público (ack/events). Autorização continua em CheckoutPixelAccess.
        RateLimiter::for('checkout-pixel', function (Request $request) {
            $pixelLimits = config('getfy.checkout_security.rate_limits', []);
            $perIp = max(1, (int) ($pixelLimits['pixel_per_minute_ip'] ?? 30));
            $perSession = max(1, (int) ($pixelLimits['pixel_per_minute_session'] ?? 60));
            $ip = (string) $request->ip();
            $token = trim((string) (
                $request->input('checkout_session_token')
                ?? $request->input('session_token')
                ?? ''
            ));

            $limits = [
                Limit::perMinute($perIp)->by('checkout-pixel:ip:'.$ip),
            ];
            if ($token !== '' && strlen($token) >= 16) {
                $limits[] = Limit::perMinute($perSession)->by('checkout-pixel:cst:'.hash('sha256', $token));
            }

            return $limits;
        });

        // P2.3 / R2-16: upload KYC autenticado — tetos por subject (tenant) + IP; não substitui auth/MIME.
        RateLimiter::for('kyc-upload', function (Request $request) {
            $limitsCfg = config('getfy.kyc_security.rate_limits', []);
            $perUserMin = max(1, (int) ($limitsCfg['upload_per_minute_user'] ?? 6));
            $perUserHour = max(1, (int) ($limitsCfg['upload_per_hour_user'] ?? 15));
            $perUserDay = max(1, (int) ($limitsCfg['upload_per_day_user'] ?? 40));
            $perIp = max(1, (int) ($limitsCfg['upload_per_minute_ip'] ?? 12));
            $ip = (string) $request->ip();

            $user = $request->user();
            $subjectId = null;
            if ($user !== null && method_exists($user, 'kycSubjectUser')) {
                try {
                    $subjectId = $user->kycSubjectUser()->id;
                } catch (\Throwable) {
                    $subjectId = $user->id;
                }
            } elseif ($user !== null) {
                $subjectId = $user->id;
            }

            $identity = $subjectId !== null ? 'user:'.$subjectId : 'ip:'.$ip;

            return [
                Limit::perMinute($perIp)->by('kyc-upload:ip:'.$ip),
                Limit::perMinute($perUserMin)->by('kyc-upload:min:'.$identity),
                Limit::perHour($perUserHour)->by('kyc-upload:hour:'.$identity),
                Limit::perDay($perUserDay)->by('kyc-upload:day:'.$identity),
            ];
        });

        Queue::after(function (): void {
            Cache::put('queue_heartbeat', now()->toIso8601String(), now()->addMinutes(5));
        });

        Event::listen(MessageSending::class, function (MessageSending $event): void {
            app(OutboundEmailRecorder::class)->recordSending($event->message, $event->data);
        });
        Event::listen(MessageSent::class, function (MessageSent $event): void {
            app(OutboundEmailRecorder::class)->markSent($event->message);
        });
        Event::listen(OrderCompleted::class, SendPanelPushOnOrderCompleted::class, 100);
        Event::listen(OrderCompleted::class, CreditTenantWalletOnOrderCompleted::class);
        Event::listen(OrderCompleted::class, NotifyCoproducersOnOrderCompleted::class);
        Event::listen(OrderCompleted::class, RecordAffiliateCommissionOnOrderCompleted::class);
        Event::listen(OrderPending::class, RecordAffiliateCommissionOnOrderPending::class);
        Event::listen(OrderCompleted::class, RecordReferralCommissionOnOrderCompleted::class);
        Event::listen(OrderCompleted::class, ForgetInertiaSharedCacheOnOrderCompleted::class);
        Event::listen(OrderCompleted::class, SyncSalesAchievementsOnOrderCompleted::class);
        Event::listen(OrderCompleted::class, IncrementCouponUsageOnOrderCompleted::class);
        Event::listen(OrderCompleted::class, GrantMemberModuleAccessOnOrderCompleted::class);
        Event::listen(OrderCompleted::class, GrantTelegramAccessOnOrderCompleted::class);
        Event::listen(OrderCompleted::class, SendAccessEmailOnOrderCompleted::class);
        Event::listen(OrderCompleted::class, SendPlatformGa4PurchaseOnOrderCompleted::class);
        Event::listen(OrderCancelled::class, [ReleaseCouponReservationOnOrderTerminal::class, 'handleCancelled']);
        Event::listen(OrderRejected::class, [ReleaseCouponReservationOnOrderTerminal::class, 'handleRejected']);
        Event::listen(OrderRejected::class, RevokeProductAccessOnOrderRejected::class);
        Event::listen(OrderRejected::class, RevokeTelegramAccessOnOrderRejected::class);
        Event::listen(OrderRefunded::class, RevokeTelegramAccessOnOrderRefunded::class);
        Event::listen(SubscriptionCancelled::class, HandleTelegramAccessOnSubscriptionCancelled::class);
        Event::listen(PixGenerated::class, SendPanelPushOnPixGenerated::class);
        Event::listen(BoletoGenerated::class, SendPanelPushOnBoletoGenerated::class);
        Event::listen(SubscriptionCancelled::class, CancelVersellPixAutoOnSubscriptionCancelled::class);
        Event::listen(SubscriptionCancelled::class, CancelLinaOpenxPixAutoOnSubscriptionCancelled::class);
        Event::listen(SubscriptionCancelled::class, CancelAsaasPixAutoOnSubscriptionCancelled::class);
        Event::listen(SubscriptionCancelled::class, CancelPushinPayPixAutoOnSubscriptionCancelled::class);
        Event::subscribe(WebhookEventSubscriber::class);
        Event::subscribe(SendApiApplicationWebhookListener::class);
        // Métricas antes de UTMify/Meta: falha sync em integração não pode impedir payment_approved.
        Event::subscribe(\App\Listeners\MetricsTrackingEventSubscriber::class);
        Event::subscribe(UtmifyEventSubscriber::class);
        Event::subscribe(MetaConversionsEventSubscriber::class);
        Event::subscribe(SpedyEventSubscriber::class);
        Event::subscribe(CademiEventSubscriber::class);
        Event::subscribe(\App\Listeners\IntegraxEventSubscriber::class);
        Event::subscribe(\App\Listeners\UazapiEventSubscriber::class);
        Event::subscribe(\App\Listeners\EvolutionEventSubscriber::class);
        Event::subscribe(\App\Listeners\PlatformWhatsappEventSubscriber::class);

    }

    private function bootCloudFolder(): void
    {
        if (! is_dir(base_path('cloud'))) {
            return;
        }

        $bootstrap = base_path('cloud/bootstrap.php');
        if (! is_file($bootstrap)) {
            return;
        }

        try {
            $register = require $bootstrap;
            if (is_callable($register)) {
                $register($this->app);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function applyPanelPushConfig(): void
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('branding_settings')) {
                return;
            }
            \App\Support\PanelPushSettings::applyToConfig();
        } catch (\Throwable) {
            //
        }
    }

    private function ensureRuntimeDirectories(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $paths = [
            storage_path('framework/cache/data'),
            storage_path('framework/sessions'),
            storage_path('framework/views'),
            storage_path('logs'),
            base_path('bootstrap/cache'),
        ];

        foreach ($paths as $path) {
            if (! is_dir($path)) {
                @mkdir($path, 0755, true);
            }
        }
    }

    /**
     * Se Redis estiver configurado mas indisponível, usa database para cache, sessão e fila.
     */
    private function fallbackRedisToDatabase(): void
    {
        $usesRedis = config('cache.default') === 'redis'
            || config('session.driver') === 'redis'
            || config('queue.default') === 'redis';

        if (! $usesRedis) {
            return;
        }

        try {
            Redis::connection()->ping();
        } catch (\Throwable $e) {
            if (config('cache.default') === 'redis') {
                config(['cache.default' => 'database']);
            }
            if (config('session.driver') === 'redis') {
                config(['session.driver' => 'database']);
            }
            if (config('queue.default') === 'redis') {
                config(['queue.default' => 'database']);
            }
        }
    }

    private function fallbackInvalidQueueConnectionToSync(): void
    {
        $default = (string) config('queue.default', 'sync');
        $connections = config('queue.connections', []);
        if (! is_array($connections) || $connections === []) {
            config(['queue.default' => 'sync']);

            return;
        }
        if (! array_key_exists($default, $connections)) {
            config(['queue.default' => 'sync']);
        }
    }
}
