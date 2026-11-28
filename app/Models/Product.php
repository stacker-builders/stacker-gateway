<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    public const TYPE_APLICATIVO = 'aplicativo';

    public const TYPE_AREA_MEMBROS = 'area_membros';

    public const TYPE_AREA_MEMBROS_EXTERNA = 'area_membros_externa';

    public const TYPE_LINK = 'link';

    public const TYPE_LINK_PAGAMENTO = 'link_pagamento';

    public const TYPE_PRODUTO_FISICO = 'produto_fisico';

    public const TYPE_TELEGRAM = 'telegram';

    public const BILLING_ONE_TIME = 'one_time';

    public const BILLING_SUBSCRIPTION = 'subscription';

    public const APPROVAL_PENDING = 'pending';

    public const APPROVAL_APPROVED = 'approved';

    public const APPROVAL_REJECTED = 'rejected';

    public const APPROVAL_SOURCE_AUTOMATIC = 'automatic';

    public const APPROVAL_SOURCE_MANUAL = 'manual';

    public const APPROVAL_SOURCE_MIGRATION = 'migration';

    protected $fillable = [
        'tenant_id',
        'name',
        'notification_name',
        'support_email',
        'support_whatsapp',
        'support_whatsapp_enabled',
        'slug',
        'checkout_slug',
        'checkout_config',
        'description',
        'category',
        'type',
        'billing_type',
        'subscription_recurrence_months',
        'image',
        'price',
        'currency',
        'is_active',
        'show_in_marketplace',
        'marketplace_approved',
        'admin_blocked',
        'approval_status',
        'approval_reason',
        'approval_source',
        'reviewed_by',
        'reviewed_at',
        'conversion_pixels',
        'member_area_config',
        'affiliate_enabled',
        'affiliate_commission_percent',
        'affiliate_manual_approval',
        'affiliate_show_in_showcase',
        'affiliate_page_url',
        'external_sales_page_enabled',
        'external_sales_page_url',
        'affiliate_support_email',
        'affiliate_showcase_description',
        'affiliate_hide_customer_data',
        'affiliate_invite_token',
        'refund_policy_days',
        'shipping_store_id',
        'physical_config',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
            'support_whatsapp_enabled' => 'boolean',
            'show_in_marketplace' => 'boolean',
            'marketplace_approved' => 'boolean',
            'admin_blocked' => 'boolean',
            'reviewed_at' => 'datetime',
            'checkout_config' => 'array',
            'member_area_config' => 'array',
            'conversion_pixels' => 'array',
            'affiliate_enabled' => 'boolean',
            'affiliate_commission_percent' => 'decimal:2',
            'affiliate_manual_approval' => 'boolean',
            'affiliate_show_in_showcase' => 'boolean',
            'external_sales_page_enabled' => 'boolean',
            'affiliate_hide_customer_data' => 'boolean',
            'refund_policy_days' => 'integer',
            'subscription_recurrence_months' => 'integer',
            'physical_config' => 'array',
        ];
    }

    public function shippingStore(): BelongsTo
    {
        return $this->belongsTo(ShippingStore::class, 'shipping_store_id');
    }

    public function isPhysical(): bool
    {
        return $this->type === self::TYPE_PRODUTO_FISICO;
    }

    public function isTelegram(): bool
    {
        return $this->type === self::TYPE_TELEGRAM;
    }

    public function telegramSetting(): HasOne
    {
        return $this->hasOne(ProductTelegramSetting::class, 'product_id');
    }

    public function requiresShippingAddress(): bool
    {
        return \App\Services\PhysicalProductAccess::globalEnabled() && $this->isPhysical();
    }

    public function hasFreeShipping(): bool
    {
        if (! $this->isPhysical()) {
            return false;
        }
        $config = is_array($this->physical_config) ? $this->physical_config : [];

        return filter_var($config['free_shipping'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    protected static function booted(): void
    {
        static::creating(function (Product $product): void {
            if (empty($product->id) && $product->getConnection()->getDriverName() !== 'sqlite') {
                $product->id = (string) Str::uuid();
            }
            if (empty($product->checkout_slug)) {
                $product->checkout_slug = static::generateUniqueCheckoutSlug();
            }
            if (empty($product->slug) && $product->tenant_id !== null) {
                $source = trim((string) ($product->name ?? ''));
                $product->slug = static::uniqueSlugForTenant(
                    (int) $product->tenant_id,
                    $source !== '' ? $source : 'produto'
                );
            }
        });

        static::updating(function (Product $product): void {
            if ($product->isDirty('checkout_slug') === false && empty($product->checkout_slug)) {
                $product->checkout_slug = static::generateUniqueCheckoutSlug();
            }
        });
    }

    public static function generateUniqueCheckoutSlug(): string
    {
        do {
            $slug = Str::lower(Str::random(7));
        } while (static::withTrashed()->where('checkout_slug', $slug)->exists());

        return $slug;
    }

    /**
     * Slug interno único por tenant (inclui produtos excluídos — constraint no banco não ignora soft delete).
     */
    public static function uniqueSlugForTenant(int $tenantId, string $source, ?string $ignoreProductId = null): string
    {
        $base = Str::slug($source);
        if ($base === '') {
            $base = 'produto';
        }

        $candidate = $base;
        $suffix = 2;
        while (static::slugExistsForTenant($tenantId, $candidate, $ignoreProductId)) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    public static function slugExistsForTenant(int $tenantId, string $slug, ?string $ignoreProductId = null): bool
    {
        $query = static::withTrashed()->forTenant($tenantId)->where('slug', $slug);
        if ($ignoreProductId !== null && $ignoreProductId !== '') {
            $query->where('id', '!=', $ignoreProductId);
        }

        return $query->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultCheckoutConfig(): array
    {
        return [
            'summary' => [
                'previous_price' => null,
                'discount_text' => '',
            ],
            'appearance' => [
                'background_color' => '#E3E3E3',
                'primary_color' => '#0ea5e9',
                'banners' => [],
                'side_banners' => [],
            ],
            'timer' => [
                'enabled' => false,
                'text' => 'Esta oferta expira em:',
                'minutes' => 15,
                'background_color' => '#000000',
                'text_color' => '#FFFFFF',
                'sticky' => true,
            ],
            'sales_notification' => [
                'enabled' => false,
                'title' => '',
                'names_per_line' => 1,
                'names' => '',
                'product_label' => '',
                'display_seconds' => 5,
                'interval_seconds' => 10,
            ],
            'template' => 'original',
            'youtube_url' => null,
            'redirect_after_purchase' => '',
            'back_redirect' => ['enabled' => false, 'url' => ''],
            'customer_fields' => [
                'name' => true,
                'cpf' => true,
                'phone' => true,
                'coupon' => false,
            ],
            'payment_gateways' => [
                'pix' => null,
                'pix_redundancy' => [],
                'card' => null,
                'card_redundancy' => [],
                'boleto' => null,
                'boleto_redundancy' => [],
                'pix_auto' => null,
                'pix_auto_redundancy' => [],
                'open_finance' => null,
                'open_finance_redundancy' => [],
                'crypto' => null,
                'crypto_redundancy' => [],
            ],
            'card_installments' => [
                'enabled' => false,
                'max' => 1,
            ],
            'payment_methods_enabled' => [
                'pix' => true,
                'card' => true,
                'boleto' => true,
                'pix_auto' => true,
                'apple_pay' => true,
                'google_pay' => true,
                'open_finance' => true,
                'paypal' => true,
            ],
            'stripe_link_enabled' => true,
            'deliverable_link' => '',
            'seo' => [
                'title' => '',
                'description' => '',
                'og_image' => null,
                'favicon' => null,
            ],
            'support_button' => [
                'enabled' => false,
                'text' => 'Suporte',
                'icon' => 'whatsapp',
                'position' => 'bottom-right',
                'url' => '',
                'color' => '#25D366',
            ],
            'footer' => [
                'enabled' => false,
                'logo_url' => '',
                'support_email' => '',
                'text' => '',
            ],
            'exit_popup' => [
                'enabled' => false,
                'triggers' => [
                    'back_button' => true,
                    'tab_switch' => true,
                    'mouse_leave_top' => false,
                    'timer_seconds' => null,
                ],
                'coupon_id' => null,
                'image' => null,
                'frequency_per_session' => 1,
                'title' => 'Espere! Temos um desconto para você',
                'description' => 'Use o cupom abaixo na próxima etapa',
                'button_accept' => 'Quero o desconto',
                'button_decline' => 'Não, obrigado',
            ],
            'reviews' => [],
            'upsell' => [
                'enabled' => false,
                'products' => [],
                'page' => [
                    'headline' => 'Quer levar isso também?',
                    'subheadline' => 'Uma oferta exclusiva preparada para você',
                    'body_text' => '',
                    'hero_image' => null,
                    'hero_video_url' => null,
                    'background_color' => '#f3f4f6',
                    'background_image' => null,
                    'show_product_just_bought' => true,
                ],
                'appearance' => [
                    'title' => 'Quer levar isso também?',
                    'subtitle' => 'Uma oferta exclusiva preparada para você',
                    'primary_color' => '#0ea5e9',
                    'button_accept' => 'Sim, quero aproveitar',
                    'button_decline' => 'Não, obrigado',
                ],
            ],
            'downsell' => [
                'enabled' => false,
                'product_id' => null,
                'product_offer_id' => null,
                'page' => [
                    'headline' => 'Última chance com desconto',
                    'subheadline' => 'Uma oferta que não pode ficar de fora',
                    'body_text' => '',
                    'hero_image' => null,
                    'hero_video_url' => null,
                    'background_color' => '#f3f4f6',
                    'background_image' => null,
                    'show_product_just_bought' => true,
                ],
                'appearance' => [
                    'title' => 'Última chance com desconto',
                    'subtitle' => 'Uma oferta que não pode ficar de fora',
                    'primary_color' => '#0ea5e9',
                    'button_accept' => 'Aceitar oferta',
                    'button_decline' => 'Não, obrigado',
                ],
            ],
        ];
    }

    /**
     * Default structure for the access email template (checkout_config.email_template).
     *
     * @return array{logo_url: string, from_name: string, subject: string, body_html: string}
     */
    public static function defaultEmailTemplate(): array
    {
        return [
            'logo_url' => '',
            'from_name' => '',
            'subject' => 'Seu acesso a {nome_produto}',
            'body_html' => '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;margin:0 auto;font-family:\'Segoe UI\',Tahoma,sans-serif;background:#f8fafc;padding:32px 24px;"><tr><td style="background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,0.08);"><table width="100%" cellpadding="0" cellspacing="0"><tr><td style="padding:32px 32px 24px;text-align:center;border-bottom:1px solid #e2e8f0;"><h1 style="margin:0;font-size:22px;font-weight:600;color:#0f172a;">Olá, {nome_cliente}!</h1></td></tr><tr><td style="padding:28px 32px;"><p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#334155;">Obrigado por adquirir <strong>{nome_produto}</strong>.</p><p style="margin:0 0 24px;font-size:16px;line-height:1.6;color:#334155;">Clique no botão abaixo para entrar na sua área de cursos:</p><p style="margin:0 0 24px;text-align:center;"><a href="{link_acesso}" style="display:inline-block;padding:14px 32px;background:#0ea5e9;color:#ffffff;text-decoration:none;font-weight:600;font-size:16px;border-radius:8px;">Entrar na área de cursos</a></p><p style="margin:0 0 24px;font-size:14px;line-height:1.5;color:#64748b;">Ou copie e cole no navegador:<br/><a href="{link_acesso}" style="color:#0ea5e9;word-break:break-all;">{link_acesso}</a></p><div style="margin:28px 0 0;padding:20px;background:#fffbeb;border:1px solid #f59e0b;border-radius:8px;"><p style="margin:0 0 10px;font-size:14px;line-height:1.5;color:#92400e;"><strong>Guarde seus dados de acesso</strong></p><p style="margin:0 0 16px;font-size:14px;line-height:1.5;color:#78350f;">Na área de cursos, entre com:</p><p style="margin:0 0 10px;font-size:14px;color:#0f172a;"><strong>E-mail:</strong> {email_cliente}</p><p style="margin:0 0 16px;font-size:15px;color:#0f172a;font-family:Consolas,\'Courier New\',monospace;font-weight:600;letter-spacing:0.02em;word-break:break-all;"><strong>Senha:</strong> {senha}</p><p style="margin:0;font-size:13px;line-height:1.5;color:#78350f;">Se você não tiver senha, use <a href="{link_esqueci_senha}" style="color:#2563eb;font-weight:600;">Esqueci minha senha</a> para criar uma nova.</p></div><p style="margin:20px 0 0;font-size:15px;line-height:1.6;color:#334155;">Aqui você pode ver todas as suas compras: <a href="{link_plataforma}" style="color:#0ea5e9;font-weight:600;word-break:break-all;">{link_plataforma}</a></p></td></tr><tr><td style="padding:20px 32px;background:#f1f5f9;border-radius:0 0 12px 12px;"><p style="margin:0;font-size:13px;color:#64748b;">Qualquer dúvida, responda este e-mail.</p></td></tr></table></td></tr></table>',
        ];
    }

    public function getCheckoutConfigAttribute(mixed $value): array
    {
        $stored = is_array($value) ? $value : (is_string($value) ? json_decode($value, true) : []);

        return array_replace_recursive(static::defaultCheckoutConfig(), $stored ?? []);
    }

    /**
     * Checkout efetivo: produto como base, oferta ou plano por cima.
     * Upsell e downsell ficam só no produto (aba do produto). Checkout de oferta/plano
     * não pode desligá-los — o builder grava o padrão desativado nesses escopos.
     *
     * @return array<string, mixed>
     */
    public static function resolvedCheckoutConfig(self $product, ?ProductOffer $offer = null, ?SubscriptionPlan $plan = null): array
    {
        $productConfig = is_array($product->checkout_config) ? $product->checkout_config : static::defaultCheckoutConfig();
        $cfg = $productConfig;
        if ($offer !== null && is_array($offer->checkout_config) && $offer->checkout_config !== []) {
            $cfg = array_replace_recursive($cfg, $offer->checkout_config);
        } elseif ($plan !== null && is_array($plan->checkout_config) && $plan->checkout_config !== []) {
            $cfg = array_replace_recursive($cfg, $plan->checkout_config);
        }
        $cfg['upsell'] = $productConfig['upsell'] ?? [];
        $cfg['downsell'] = $productConfig['downsell'] ?? [];

        return $cfg;
    }

    /**
     * Flags `payment_methods_enabled` efetivas no checkout (produto + oferta/plano), alinhado ao {@see CheckoutController::show}.
     *
     * @return array<string, bool>
     */
    public static function resolvedPaymentMethodsEnabled(self $product, ?ProductOffer $offer = null, ?SubscriptionPlan $plan = null): array
    {
        $defaults = static::defaultCheckoutConfig();
        /** @var array<string, bool> $basePm */
        $basePm = is_array($defaults['payment_methods_enabled'] ?? null)
            ? $defaults['payment_methods_enabled']
            : [];
        $cfg = array_replace_recursive($defaults, is_array($product->checkout_config) ? $product->checkout_config : []);
        if ($offer !== null && $offer->checkout_config !== null && is_array($offer->checkout_config) && $offer->checkout_config !== []) {
            $cfg = array_replace_recursive($cfg, $offer->checkout_config);
        } elseif ($plan !== null && $plan->checkout_config !== null && is_array($plan->checkout_config) && $plan->checkout_config !== []) {
            $cfg = array_replace_recursive($cfg, $plan->checkout_config);
        }
        $pm = $cfg['payment_methods_enabled'] ?? [];
        if (! is_array($pm)) {
            $merged = $basePm;
        } else {
            $merged = array_merge($basePm, $pm);
        }

        $platformEnabled = \App\Services\PlatformPaymentMethods::platformEnabled();
        foreach (\App\Services\PlatformPaymentMethods::METHOD_KEYS as $methodKey) {
            if (($platformEnabled[$methodKey] ?? true) === false) {
                $merged[$methodKey] = false;
            }
        }

        return $merged;
    }

    /**
     * Flags padrão por entrada de pixel (checkout / CAPI).
     *
     * @return array{fire_purchase_on_pix: bool, fire_purchase_on_boleto: bool, disable_order_bump_events: bool}
     */
    public static function defaultConversionPixelEntryFlags(): array
    {
        return [
            'fire_purchase_on_pix' => true,
            'fire_purchase_on_boleto' => true,
            'disable_order_bump_events' => false,
        ];
    }

    /**
     * Default structure for conversion pixels (Meta, TikTok, Google Ads, GA4, custom scripts).
     * Plataformas principais usam { enabled, entries: [...] }; legado (objeto plano) é normalizado na leitura.
     *
     * @return array<string, mixed>
     */
    public static function defaultConversionPixels(): array
    {
        $emptyPlatform = ['enabled' => false, 'entries' => []];

        return [
            'meta' => $emptyPlatform,
            'tiktok' => $emptyPlatform,
            'google_ads' => $emptyPlatform,
            'google_analytics' => $emptyPlatform,
            'custom_script' => [],
        ];
    }

    /**
     * Nome opcional do pixel Meta (rótulo na tela do infoprodutor).
     */
    public static function normalizePixelEntryName(mixed $raw): string
    {
        $name = trim((string) $raw);
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim($name);
        if (mb_strlen($name) > 80) {
            $name = mb_substr($name, 0, 80);
        }

        return $name;
    }

    /**
     * Pixel ID do Meta: apenas dígitos (aceita colar "ID: 1234567890").
     */
    public static function normalizePixelIdString(string $raw): string
    {
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        $len = strlen($digits);

        return ($len >= 5 && $len <= 20) ? $digits : '';
    }

    /**
     * Pixel ID do TikTok: letras e números (aceita colar um rótulo junto do código).
     */
    public static function normalizeTiktokPixelIdString(string $raw): string
    {
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', trim($raw)) ?? '';
        $len = strlen($id);

        return ($len >= 5 && $len <= 64) ? $id : '';
    }

    /**
     * Normaliza um bloco de plataforma (novo formato com entries ou legado com pixel_id / conversion_id na raiz).
     *
     * @param  array<string, mixed>  $block
     * @return array{enabled: bool, entries: list<array<string, mixed>>}
     */
    public static function normalizeConversionPixelBlock(array $block, string $platform): array
    {
        $enabled = filter_var($block['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $flagsBase = static::defaultConversionPixelEntryFlags();
        $entries = [];

        $hasEntriesKey = array_key_exists('entries', $block) && is_array($block['entries']);

        if ($hasEntriesKey) {
            foreach ($block['entries'] as $e) {
                if (! is_array($e)) {
                    continue;
                }
                $flags = $flagsBase;
                foreach (['fire_purchase_on_pix', 'fire_purchase_on_boleto', 'disable_order_bump_events'] as $fk) {
                    if (array_key_exists($fk, $e)) {
                        $flags[$fk] = filter_var($e[$fk], FILTER_VALIDATE_BOOLEAN);
                    }
                }
                $id = trim((string) ($e['id'] ?? ''));
                if ($id === '') {
                    $id = Str::uuid()->toString();
                }

                if ($platform === 'meta' || $platform === 'tiktok') {
                    $pixelId = static::normalizedPixelIdForPlatform($platform, (string) ($e['pixel_id'] ?? ''));
                    if ($pixelId === '') {
                        continue;
                    }
                    $row = [
                        'id' => $id,
                        'pixel_id' => $pixelId,
                        'access_token' => trim((string) ($e['access_token'] ?? '')),
                    ];
                    if ($platform === 'meta') {
                        $row['name'] = static::normalizePixelEntryName($e['name'] ?? '');
                    }
                    $entries[] = $row + $flags;
                } elseif ($platform === 'google_ads') {
                    $convId = trim((string) ($e['conversion_id'] ?? ''));
                    if ($convId === '') {
                        continue;
                    }
                    $entries[] = [
                        'id' => $id,
                        'conversion_id' => $convId,
                        'conversion_label' => trim((string) ($e['conversion_label'] ?? '')),
                    ] + $flags;
                } elseif ($platform === 'google_analytics') {
                    $mid = trim((string) ($e['measurement_id'] ?? ''));
                    if ($mid === '') {
                        continue;
                    }
                    $entries[] = [
                        'id' => $id,
                        'measurement_id' => $mid,
                    ] + $flags;
                }
            }
        } else {
            $flags = $flagsBase;
            foreach (['fire_purchase_on_pix', 'fire_purchase_on_boleto', 'disable_order_bump_events'] as $fk) {
                if (array_key_exists($fk, $block)) {
                    $flags[$fk] = filter_var($block[$fk], FILTER_VALIDATE_BOOLEAN);
                }
            }
            $id = Str::uuid()->toString();

            if ($platform === 'meta' || $platform === 'tiktok') {
                $pixelId = static::normalizedPixelIdForPlatform($platform, (string) ($block['pixel_id'] ?? ''));
                $accessToken = trim((string) ($block['access_token'] ?? ''));
                if ($pixelId !== '' || $accessToken !== '') {
                    $row = [
                        'id' => $id,
                        'pixel_id' => $pixelId,
                        'access_token' => $accessToken,
                    ];
                    if ($platform === 'meta') {
                        $row['name'] = static::normalizePixelEntryName($block['name'] ?? '');
                    }
                    $entries[] = $row + $flags;
                }
            } elseif ($platform === 'google_ads') {
                $convId = trim((string) ($block['conversion_id'] ?? ''));
                if ($convId !== '') {
                    $entries[] = [
                        'id' => $id,
                        'conversion_id' => $convId,
                        'conversion_label' => trim((string) ($block['conversion_label'] ?? '')),
                    ] + $flags;
                }
            } elseif ($platform === 'google_analytics') {
                $mid = trim((string) ($block['measurement_id'] ?? ''));
                if ($mid !== '') {
                    $entries[] = [
                        'id' => $id,
                        'measurement_id' => $mid,
                    ] + $flags;
                }
            }
        }

        return [
            'enabled' => $enabled,
            'entries' => array_values($entries),
        ];
    }

    private static function normalizedPixelIdForPlatform(string $platform, string $raw): string
    {
        if ($platform === 'tiktok') {
            return static::normalizeTiktokPixelIdString($raw);
        }

        return static::normalizePixelIdString($raw);
    }

    public function getConversionPixelsAttribute(mixed $value): array
    {
        $stored = is_array($value) ? $value : (is_string($value) ? json_decode($value, true) : []);
        if (! is_array($stored)) {
            $stored = [];
        }
        foreach (['meta', 'tiktok', 'google_ads', 'google_analytics'] as $key) {
            $raw = isset($stored[$key]) && is_array($stored[$key]) ? $stored[$key] : [];
            $stored[$key] = static::normalizeConversionPixelBlock($raw, $key);
        }
        if (! isset($stored['custom_script']) || ! is_array($stored['custom_script'])) {
            $stored['custom_script'] = [];
        }

        return $stored;
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultMemberAreaConfig(): array
    {
        return [
            'theme' => [
                'primary' => '#0ea5e9',
                'background' => '#18181b',
                'sidebar_bg' => '#27272a',
                'text' => '#f8fafc',
                'accent' => '#38bdf8',
            ],
            'hero' => [
                'image_url' => null,
                'image_url_desktop' => null,
                'image_url_mobile' => null,
                'title' => '',
                'subtitle' => '',
                'overlay' => true,
            ],
            'header' => [
                'logo_url' => null,
            ],
            'logos' => [
                'logo_light' => '',
                'logo_dark' => '',
                'favicon' => '',
            ],
            'sidebar' => [
                'collapsible' => true,
                'items' => [
                    ['title' => 'Início', 'icon' => 'home', 'link' => '/', 'open_external' => false],
                ],
            ],
            'login' => [
                'logo' => '',
                'background_image' => '',
                'background_color' => '#18181b',
                'primary_color' => '#0ea5e9',
                'title' => 'Área de Membros',
                'subtitle' => 'Entre com seu e-mail e senha',
                'password_mode' => 'auto',
                'default_password' => '',
                'login_without_password' => false,
            ],
            'pwa' => [
                'name' => '',
                'short_name' => '',
                'theme_color' => '#0ea5e9',
                'push_enabled' => false,
            ],
            'certificate' => [
                'enabled' => false,
                'title' => '',
                'release_mode' => 'completion_percent',
                'completion_percent' => 100,
                'days_after_access' => 0,
                'template_url' => null,
                'signature_text' => '',
                'font_family' => 'sans-serif',
                'duration_text' => '',
                'platform_name' => '',
                'header_text' => 'Certificado de conclusão',
                'recipient_intro_text' => 'Certificamos que',
                'completion_text' => 'completou com sucesso o curso em',
                'issued_on_text' => 'em',
                'instructor_label_text' => 'Assinatura do Instrutor',
                'platform_label_text' => 'Plataforma de Cursos',
                'duration_label_text' => 'Duração',
                'print_format' => 'A4',
                'font_scale' => 100,
                'duration_enabled' => true,
                'body_template' => '',
                'layout' => [
                    'background_only' => false,
                    'custom_positions' => false,
                    'fields' => [
                        'header' => ['visible' => true, 'x' => 50, 'y' => 14, 'w' => 80, 'align' => 'center'],
                        'title' => ['visible' => true, 'x' => 50, 'y' => 28, 'w' => 80, 'align' => 'center'],
                        'body' => ['visible' => true, 'x' => 50, 'y' => 45, 'w' => 70, 'align' => 'center'],
                        'date' => ['visible' => true, 'x' => 50, 'y' => 62, 'w' => 50, 'align' => 'center'],
                        'duration' => ['visible' => true, 'x' => 50, 'y' => 70, 'w' => 45, 'align' => 'center'],
                        'signature' => ['visible' => true, 'x' => 22, 'y' => 85, 'w' => 36, 'align' => 'left'],
                        'platform' => ['visible' => true, 'x' => 78, 'y' => 85, 'w' => 36, 'align' => 'right'],
                    ],
                ],
            ],
            'comments_enabled' => false,
            'comments_require_approval' => true,
            'lesson_offer' => [
                'enabled' => false,
                'product_id' => null,
                'button_text' => 'Comprar',
            ],
            'gamification' => [
                'enabled' => false,
                'achievements' => [],
            ],
        ];
    }

    public function getMemberAreaConfigAttribute(mixed $value): array
    {
        if ($this->type !== self::TYPE_AREA_MEMBROS) {
            return [];
        }
        $stored = is_array($value) ? $value : (is_string($value) ? json_decode($value, true) : []);
        $config = array_replace_recursive(static::defaultMemberAreaConfig(), $stored ?? []);
        // Normalizar tons azulados antigos (slate) para cinza grafite
        $theme = $config['theme'] ?? [];
        if (($theme['background'] ?? '') === '#0f172a') {
            $config['theme']['background'] = '#18181b';
        }
        if (($theme['sidebar_bg'] ?? '') === '#1e293b') {
            $config['theme']['sidebar_bg'] = '#27272a';
        }

        return $config;
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'product_user')->withTimestamps();
    }

    public function tenantOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tenant_id', 'id');
    }

    /** Produto pode ser vendido no checkout (ativo, aprovado e não bloqueado pela plataforma). */
    public function isAvailableForPurchase(): bool
    {
        if (! (bool) $this->is_active || (bool) $this->admin_blocked) {
            return false;
        }

        if (\Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'approval_status')) {
            $status = $this->approval_status ?? self::APPROVAL_APPROVED;

            if ($status !== self::APPROVAL_APPROVED) {
                return false;
            }
        }

        if ($this->isTelegram()) {
            return app(\App\Services\Telegram\TelegramProductDeliveryService::class)->canSellProduct($this);
        }

        return true;
    }

    public function scopeAvailableForPurchase(Builder $query): Builder
    {
        $query->where('is_active', true)->where('admin_blocked', false);

        if (\Illuminate\Support\Facades\Schema::hasColumn((new static)->getTable(), 'approval_status')) {
            $query->where('approval_status', self::APPROVAL_APPROVED);
        }

        // Telegram no checkout: política do painel (global ou seller com vendas "Habilitada").
        $delivery = app(\App\Services\Telegram\TelegramProductDeliveryService::class);
        if (! $delivery->automaticDeliveryOperational()) {
            $allowedTenants = \App\Services\Telegram\TelegramSellerPolicy::tenantIdsWithSalesForcedEnabled();
            $envAllowlist = config('telegram.product_sales_tenant_ids', []);
            if (is_array($envAllowlist) && $envAllowlist !== []) {
                $allowedTenants = array_values(array_unique(array_merge(
                    $allowedTenants,
                    array_map('intval', $envAllowlist)
                )));
            }

            if ($allowedTenants === []) {
                $query->where('type', '!=', self::TYPE_TELEGRAM);
            } else {
                $query->where(function (Builder $inner) use ($allowedTenants) {
                    $inner->where('type', '!=', self::TYPE_TELEGRAM)
                        ->orWhereIn('tenant_id', $allowedTenants);
                });
            }
        }

        return $query;
    }

    public function scopeListedOnMarketplace(Builder $query): Builder
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn((new static)->getTable(), 'show_in_marketplace')) {
            return $query->whereRaw('0 = 1');
        }

        $query->where('show_in_marketplace', true);

        if (\Illuminate\Support\Facades\Schema::hasColumn((new static)->getTable(), 'marketplace_approved')) {
            $query->where('marketplace_approved', true);
        }

        return $query;
    }

    public function isApprovalApproved(): bool
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'approval_status')) {
            return true;
        }

        return ($this->approval_status ?? self::APPROVAL_APPROVED) === self::APPROVAL_APPROVED;
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function scopeForTenant($query, ?int $tenantId)
    {
        if ($tenantId === null) {
            return $query->whereNull('tenant_id');
        }

        return $query->where('tenant_id', $tenantId);
    }

    public function memberAreaDomain(): HasOne
    {
        return $this->hasOne(MemberAreaDomain::class);
    }

    public function memberSections(): HasMany
    {
        return $this->hasMany(MemberSection::class)->orderBy('position');
    }

    public function memberInternalProducts(): HasMany
    {
        return $this->hasMany(MemberInternalProduct::class)->orderBy('position');
    }

    public function memberTurmas(): HasMany
    {
        return $this->hasMany(MemberTurma::class)->orderBy('position');
    }

    public function memberComments(): HasMany
    {
        return $this->hasMany(MemberComment::class);
    }

    public function memberCommunityPages(): HasMany
    {
        return $this->hasMany(MemberCommunityPage::class)->orderBy('position');
    }

    public function memberAchievementUnlocks(): HasMany
    {
        return $this->hasMany(MemberAchievementUnlock::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(ProductOffer::class)->orderBy('position');
    }

    public function subscriptionPlans(): HasMany
    {
        return $this->hasMany(SubscriptionPlan::class)->orderBy('position');
    }

    public function orderBumps(): HasMany
    {
        return $this->hasMany(ProductOrderBump::class)->orderBy('position');
    }

    public function bundleItems(): HasMany
    {
        return $this->hasMany(ProductBundleItem::class, 'parent_product_id')->orderBy('position');
    }

    public function bundledProducts(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'product_bundle_items',
            'parent_product_id',
            'included_product_id'
        )->withPivot('position')->orderBy('product_bundle_items.position');
    }

    public function coproducers(): HasMany
    {
        return $this->hasMany(ProductCoproducer::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function affiliateEnrollments(): HasMany
    {
        return $this->hasMany(ProductAffiliateEnrollment::class);
    }

    public static function generateAffiliateInviteToken(): string
    {
        do {
            $token = Str::lower(Str::random(40));
        } while (self::query()->where('affiliate_invite_token', $token)->exists());

        return $token;
    }

    public function ensureAffiliateInviteToken(): string
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'affiliate_invite_token')) {
            return '';
        }

        $current = trim((string) ($this->affiliate_invite_token ?? ''));
        if ($current !== '') {
            return $current;
        }

        $this->affiliate_invite_token = self::generateAffiliateInviteToken();
        $this->save();

        return (string) $this->affiliate_invite_token;
    }

    public function regenerateAffiliateInviteToken(): string
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'affiliate_invite_token')) {
            return '';
        }

        $this->affiliate_invite_token = self::generateAffiliateInviteToken();
        $this->save();

        return (string) $this->affiliate_invite_token;
    }

    public function affiliateJoinUrl(): ?string
    {
        $token = trim((string) ($this->affiliate_invite_token ?? ''));
        if ($token === '') {
            return null;
        }

        return url('/afiliar/'.$token);
    }

    public static function findByAffiliateInviteToken(string $token): ?self
    {
        $token = Str::lower(trim($token));
        if ($token === '' || ! \Illuminate\Support\Facades\Schema::hasColumn((new static)->getTable(), 'affiliate_invite_token')) {
            return null;
        }

        return self::query()->where('affiliate_invite_token', $token)->first();
    }

    /**
     * Soma dos % de co-produtores (pendentes ou ativos) que participam de vendas por afiliado.
     */
    public function sumCoproducerPercentOnAffiliateSales(): float
    {
        ProductCoproducer::expireOverdue();

        return round((float) $this->coproducers()
            ->whereIn('status', [ProductCoproducer::STATUS_PENDING, ProductCoproducer::STATUS_ACTIVE])
            ->where('commission_on_affiliate_sales', true)
            ->sum('commission_percent'), 2);
    }

    /**
     * Co-produtores (vendas afiliado) + % afiliado não pode exceder 100% do bruto.
     */
    public function affiliateCommissionTotalsValid(): bool
    {
        if (! $this->affiliate_enabled) {
            return true;
        }
        $aff = (float) $this->affiliate_commission_percent;
        if ($aff <= 0) {
            return true;
        }

        return $this->sumCoproducerPercentOnAffiliateSales() + $aff <= 100.01;
    }

    public function hasMemberAreaAccess(User $user): bool
    {
        // Administrador da plataforma: preview de moderação (sem matrícula).
        if ($user->canAccessPlatformPanel()) {
            return true;
        }

        // Admin/Infoprodutor do mesmo tenant do produto tem acesso automático à área de membros
        // (usuário de equipe não deve ganhar acesso automático)
        if (($user->isAdmin() || $user->isInfoprodutor()) && $user->tenant_id === $this->tenant_id) {
            return true;
        }
        $hasProductAccess = $this->users()->where('user_id', $user->id)->exists();
        if (! $hasProductAccess) {
            return false;
        }

        if (($this->billing_type ?? self::BILLING_ONE_TIME) !== self::BILLING_SUBSCRIPTION) {
            return true;
        }

        $today = now()->startOfDay();

        return Subscription::query()
            ->where('user_id', $user->id)
            ->where('product_id', $this->id)
            ->where('status', Subscription::STATUS_ACTIVE)
            ->where(function ($q) use ($today) {
                $q->whereDate('current_period_end', '>=', $today->toDateString())
                    ->orWhere(function ($q2) {
                        $q2->whereNull('current_period_end')
                            ->whereHas('subscriptionPlan', fn ($plan) => $plan->where('interval', SubscriptionPlan::INTERVAL_LIFETIME));
                    });
            })
            ->exists();
    }

    /**
     * @return array<string, array{label: string, description: string, available: bool}>
     */
    public static function typeConfig(): array
    {
        return [
            self::TYPE_APLICATIVO => [
                'label' => 'Aplicativo',
                'description' => 'App próprio com PWA. Subdomínio ou domínio customizado (em breve).',
                'available' => false,
            ],
            self::TYPE_AREA_MEMBROS => [
                'label' => 'Área de membros',
                'description' => 'Área exclusiva para alunos com PWA. Subdomínio ou domínio customizado.',
                'available' => true,
            ],
            self::TYPE_AREA_MEMBROS_EXTERNA => [
                'label' => 'Área de membros externa',
                'description' => 'Entrega o acesso em uma plataforma externa (ex.: Cademí) após o pagamento.',
                'available' => true,
            ],
            self::TYPE_LINK => [
                'label' => 'Link',
                'description' => 'Entrega por link único após a compra.',
                'available' => true,
            ],
            self::TYPE_LINK_PAGAMENTO => [
                'label' => 'Somente link de pagamento',
                'description' => 'Apenas gera link de checkout, sem entrega automática.',
                'available' => true,
            ],
            self::TYPE_TELEGRAM => [
                'label' => 'Telegram',
                'description' => 'Venda acesso a grupos e canais privados do Telegram com gerenciamento automático de assinantes.',
                'available' => true,
            ],
            self::TYPE_PRODUTO_FISICO => [
                'label' => 'Produto físico',
                'description' => 'Envio por correio/transportadora. Configure frete e endereço de entrega no checkout.',
                'available' => true,
            ],
        ];
    }

    public static function typeLabel(?string $type): string
    {
        if ($type === null || $type === '') {
            return '—';
        }

        return self::typeConfig()[$type]['label'] ?? $type;
    }

    /**
     * @return array<string, string>
     */
    public static function billingTypeLabels(): array
    {
        return [
            self::BILLING_ONE_TIME => 'Pagamento único',
            self::BILLING_SUBSCRIPTION => 'Assinatura',
        ];
    }

    /**
     * Categorias disponíveis para classificação do infoproduto.
     *
     * @return array<string, string>
     */
    public static function categoryLabels(): array
    {
        return [
            'educacao_e_cursos' => 'Educação e Cursos',
            'negocios_e_empreendedorismo' => 'Negócios e Empreendedorismo',
            'marketing_e_vendas' => 'Marketing e Vendas',
            'financas_e_investimentos' => 'Finanças e Investimentos',
            'tecnologia_e_inovacao' => 'Tecnologia e Inovação',
            'saude_e_bem_estar' => 'Saúde e Bem-estar',
            'desenvolvimento_pessoal' => 'Desenvolvimento Pessoal',
            'lifestyle_e_hobbies' => 'Lifestyle e Hobbies',
            'conteudo_e_recursos_digitais' => 'Conteúdo e Recursos Digitais',
            'automotivos' => 'Automotivos',
            'religiao' => 'Religião',
            'outros' => 'Outros',
        ];
    }

    /**
     * @return list<string>
     */
    public static function categoryKeys(): array
    {
        return array_keys(self::categoryLabels());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function categoriesForSelect(): array
    {
        $out = [];
        foreach (self::categoryLabels() as $value => $label) {
            $out[] = ['value' => $value, 'label' => $label];
        }

        return $out;
    }

    public static function normalizeCategoryFilter(?string $category): string
    {
        $category = trim((string) $category);
        if ($category === '' || $category === 'all') {
            return '';
        }
        if ($category === 'uncategorized') {
            return 'uncategorized';
        }

        return in_array($category, self::categoryKeys(), true) ? $category : '';
    }

    public function scopeOfCategory(Builder $query, ?string $category): Builder
    {
        $normalized = self::normalizeCategoryFilter($category);
        if ($normalized === '') {
            return $query;
        }
        if ($normalized === 'uncategorized') {
            return $query->where(function (Builder $q) {
                $q->whereNull('category')->orWhere('category', '');
            });
        }

        return $query->where('category', $normalized);
    }
}
