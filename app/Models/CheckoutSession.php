<?php

namespace App\Models;

use App\Support\Rls\TenantOwnershipGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class CheckoutSession extends Model
{
    /** Query/body keys gravadas na sessão, no pedido (metadata) e enviadas à UTMfy. */
    public const TRACKING_FIELD_KEYS = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
        'sck',
        'src',
    ];

    public const STEP_VISIT = 'visit';

    public const STEP_FORM_STARTED = 'form_started';

    public const STEP_FORM_FILLED = 'form_filled';

    public const STEP_CONVERTED = 'converted';

    /** Janela após interação no checkout para contar abandono (relatórios) e disparar webhook. */
    public const ABANDONMENT_GRACE_MINUTES = 10;

    protected $fillable = [
        'tenant_id', 'product_id', 'product_offer_id', 'subscription_plan_id',
        'checkout_slug', 'session_token', 'step', 'form_started_at', 'form_filled_at',
        'email', 'name', 'cpf', 'phone',
        'customer_ip', 'order_id',
        'meta_fbp', 'meta_fbc', 'meta_fbclid', 'meta_user_agent', 'meta_page_url', 'affiliate_ref',
        'metrics_session_key',
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'sck', 'src',
        'from_marketplace',
        'abandoned_webhook_fired_at',
    ];

    protected static function booted(): void
    {
        static::saving(function (CheckoutSession $session) {
            TenantOwnershipGuard::assertModelProductOwnership($session);
        });
    }

    protected function casts(): array
    {
        return [
            'form_started_at' => 'datetime',
            'form_filled_at' => 'datetime',
            'abandoned_webhook_fired_at' => 'datetime',
            'from_marketplace' => 'boolean',
        ];
    }

    public static function abandonmentEligibilityCutoff(): \Illuminate\Support\Carbon
    {
        return now()->subMinutes(self::ABANDONMENT_GRACE_MINUTES);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>  $query
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>
     */
    public function scopeWhereAbandonmentVisitEligible($query)
    {
        return $query
            ->where('step', self::STEP_VISIT)
            ->whereNull('order_id')
            ->where('created_at', '<=', self::abandonmentEligibilityCutoff());
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>  $query
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>
     */
    public function scopeWhereAbandonmentFormEligible($query)
    {
        $cutoff = self::abandonmentEligibilityCutoff();

        return $query
            ->whereIn('step', [self::STEP_FORM_STARTED, self::STEP_FORM_FILLED])
            ->whereNull('order_id')
            ->whereRaw(
                self::lastActivitySql().' <= ?',
                [$cutoff]
            );
    }

    /**
     * Carrinho abandonado válido para dashboard/relatórios (alinhado ao webhook).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>  $query
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>
     */
    public function scopeWhereAbandonmentValid($query)
    {
        $cutoff = self::abandonmentEligibilityCutoff();

        return $query
            ->whereIn('step', [self::STEP_FORM_STARTED, self::STEP_FORM_FILLED])
            ->whereNull('order_id')
            ->whereNotNull('tenant_id')
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->whereRaw(self::lastActivitySql().' <= ?', [$cutoff]);
    }

    /**
     * Filtra abandono pela última interação no checkout (não pelo created_at da sessão).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>  $query
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>
     */
    public function scopeWhereAbandonmentActivityBetween($query, ?string $start, ?string $end)
    {
        $expr = self::lastActivitySql();

        if ($start && $end) {
            return $query->whereRaw("{$expr} BETWEEN ? AND ?", [$start, $end]);
        }
        if ($start) {
            return $query->whereRaw("{$expr} >= ?", [$start]);
        }
        if ($end) {
            return $query->whereRaw("{$expr} <= ?", [$end]);
        }

        return $query;
    }

    public static function lastActivitySql(): string
    {
        return 'COALESCE(form_filled_at, form_started_at, updated_at, created_at)';
    }

    public function lastActivityAt(): \Illuminate\Support\Carbon
    {
        return $this->form_filled_at
            ?? $this->form_started_at
            ?? $this->updated_at
            ?? $this->created_at
            ?? now();
    }

    /**
     * Sessão com venda efetivamente aprovada (pedido completed), não apenas checkout iniciado/pendente.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>  $query
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\CheckoutSession>
     */
    public function scopeWhereFunnelConversionCompleted($query)
    {
        return $query->whereHas('order', fn ($orderQuery) => $orderQuery->where('status', 'completed'));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productOffer(): BelongsTo
    {
        return $this->belongsTo(ProductOffer::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function scopeForTenant($query, ?int $tenantId)
    {
        return $tenantId === null
            ? $query->whereNull('tenant_id')
            : $query->where('tenant_id', $tenantId);
    }

    private const UTM_VARCHAR_MAX = 255;

    private const META_ATTRIBUTION_MAX = 512;

    public static function truncateTrackingValue(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) <= $max) {
            return $trimmed;
        }

        return mb_substr($trimmed, 0, $max);
    }

    /**
     * @return array<string, string|null>
     */
    public static function trackingFromQuery(Request $request): array
    {
        $varcharKeys = ['utm_source', 'utm_medium', 'utm_campaign'];
        $out = [];
        foreach (self::TRACKING_FIELD_KEYS as $k) {
            $v = $request->query($k);
            if (! is_string($v) || trim($v) === '') {
                $out[$k] = null;

                continue;
            }

            $max = in_array($k, $varcharKeys, true) ? self::UTM_VARCHAR_MAX : PHP_INT_MAX;
            $out[$k] = self::truncateTrackingValue($v, $max);
        }

        return $out;
    }

    /**
     * Meta click id from ad landing URL (`?fbclid=`).
     *
     * @return array{meta_fbclid?: string, meta_fbc?: string}
     */
    public static function metaAttributionFromQuery(Request $request): array
    {
        $fbclid = $request->query('fbclid');
        if (! is_string($fbclid) || trim($fbclid) === '') {
            return [];
        }

        $fbclid = self::truncateTrackingValue($fbclid, self::META_ATTRIBUTION_MAX);
        if ($fbclid === null) {
            return [];
        }

        $fbc = self::truncateTrackingValue(
            self::buildFbcFromFbclid($fbclid),
            self::META_ATTRIBUTION_MAX
        );

        return array_filter([
            'meta_fbclid' => $fbclid,
            'meta_fbc' => $fbc,
        ], fn ($v) => is_string($v) && $v !== '');
    }

    public static function buildFbcFromFbclid(string $fbclid): string
    {
        return 'fb.1.'.(int) (microtime(true) * 1000).'.'.trim($fbclid);
    }

    /**
     * Omite atributos cujas colunas ainda não existem (deploy antes do migrate).
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function filterAttributesForExistingColumns(array $attributes): array
    {
        if (! Schema::hasTable('checkout_sessions')) {
            return $attributes;
        }

        $out = [];
        foreach ($attributes as $key => $value) {
            if (Schema::hasColumn('checkout_sessions', $key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** Colunas para `with(['checkoutSession:…'])` em pedidos. */
    public static function eagerSelectForOrderRelation(): string
    {
        return 'id,order_id,'.implode(',', self::TRACKING_FIELD_KEYS);
    }

    public function captureMarketplaceOrigin(Request $request): void
    {
        if ($request->query('origem') !== 'marketplace') {
            return;
        }

        if (! Schema::hasColumn($this->getTable(), 'from_marketplace') || $this->from_marketplace) {
            return;
        }

        $this->from_marketplace = true;
        $this->save();
    }

    /**
     * @param  array<string, mixed>  $orderMetadata
     * @return array<string, mixed>
     */
    public static function applyMarketplaceOrigin(array $orderMetadata, ?self $session): array
    {
        if ($session && Schema::hasColumn('checkout_sessions', 'from_marketplace') && $session->from_marketplace) {
            $orderMetadata['marketplace'] = true;
        }

        return $orderMetadata;
    }
}
