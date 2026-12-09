<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CouponCheckoutService
{
    /** TTL de reserva para pedidos pendentes abandonados (horas). */
    public const RESERVATION_TTL_HOURS = 48;

    public function findForProduct(Product $product, string $code): ?Coupon
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        return Coupon::forTenant($product->tenant_id)
            ->whereRaw('LOWER(code) = ?', [strtolower($code)])
            ->get()
            ->first(fn (Coupon $coupon) => $coupon->appliesToProduct($product));
    }

    /**
     * @return array{discount_amount: float, final_price: float, coupon: Coupon}
     */
    public function applyOrFail(Product $product, string $code, float $priceBrl): array
    {
        $coupon = $this->findForProduct($product, $code);
        if ($coupon === null) {
            throw ValidationException::withMessages([
                'coupon_code' => ['Cupom inválido ou não disponível para este produto.'],
            ]);
        }

        $this->releaseExpiredReservations($coupon);

        $result = $coupon->fresh()?->applyTo($product, $priceBrl);
        if ($result === null) {
            throw ValidationException::withMessages([
                'coupon_code' => ['Este cupom não pode ser aplicado (expirado, limite de usos atingido ou valor mínimo não atingido).'],
            ]);
        }

        return [
            'discount_amount' => $result['discount_amount'],
            'final_price' => $result['final_price'],
            'coupon' => $coupon,
        ];
    }

    /**
     * Aplica cupom sem lançar exceção (cotação de frete, estimativas).
     */
    public function tryApply(Product $product, ?string $couponCode, float $priceBrl): float
    {
        $couponCode = $couponCode !== null ? trim($couponCode) : null;
        if ($couponCode === null || $couponCode === '') {
            return $priceBrl;
        }

        $coupon = $this->findForProduct($product, $couponCode);
        if ($coupon === null) {
            return $priceBrl;
        }

        $result = $coupon->applyTo($product, $priceBrl);

        return $result !== null ? $result['final_price'] : $priceBrl;
    }

    /**
     * @return array{amount: float, discount_amount: float, coupon_code: ?string}
     */
    public function applyOptional(Product $product, ?string $couponCode, float $priceBrl): array
    {
        $couponCode = $couponCode !== null ? trim($couponCode) : null;
        if ($couponCode === null || $couponCode === '') {
            return [
                'amount' => $priceBrl,
                'discount_amount' => 0.0,
                'coupon_code' => null,
            ];
        }

        $applied = $this->applyOrFail($product, $couponCode, $priceBrl);

        return [
            'amount' => $applied['final_price'],
            'discount_amount' => $applied['discount_amount'],
            'coupon_code' => $couponCode,
        ];
    }

    /**
     * Reserva atômica de 1 uso para pedido pendente. Idempotente por pedido.
     * Retorna false se max_uses esgotado (não altera pedido já pago).
     */
    public function reserveForOrder(Order $order): bool
    {
        $code = trim((string) ($order->coupon_code ?? ''));
        if ($code === '') {
            return true;
        }

        $metadata = is_array($order->metadata) ? $order->metadata : [];
        if (! empty($metadata['coupon_reserved']) || ! empty($metadata['coupon_usage_counted'])) {
            return true;
        }

        $coupon = Coupon::forTenant($order->tenant_id)
            ->whereRaw('LOWER(code) = ?', [strtolower($code)])
            ->first();

        if ($coupon === null) {
            return false;
        }

        $this->releaseExpiredReservations($coupon);

        return DB::transaction(function () use ($coupon, $order, $metadata): bool {
            /** @var Coupon $locked */
            $locked = Coupon::query()->whereKey($coupon->id)->lockForUpdate()->firstOrFail();

            if (! $this->hasAvailability($locked)) {
                return false;
            }

            if ($this->supportsReservedCount()) {
                Coupon::query()->whereKey($locked->id)->increment('reserved_count');
            }

            $metadata['coupon_reserved'] = true;
            $metadata['coupon_reserved_at'] = now()->toIso8601String();
            $metadata['coupon_id'] = $locked->id;
            $order->forceFill(['metadata' => $metadata])->saveQuietly();

            return true;
        });
    }

    /**
     * Libera reserva de pedido cancelado/rejeitado/expirado/rollback (não toca used_count).
     *
     * @param  bool  $persistMetadata  false quando o pedido será deletado em seguida
     */
    public function releaseReservationFromOrder(Order $order, bool $persistMetadata = true): void
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        if (empty($metadata['coupon_reserved']) || ! empty($metadata['coupon_usage_counted'])) {
            return;
        }
        if (! empty($metadata['coupon_reservation_released_at'])) {
            return;
        }

        $couponId = (int) ($metadata['coupon_id'] ?? 0);
        $code = trim((string) ($order->coupon_code ?? ''));

        DB::transaction(function () use ($order, $metadata, $couponId, $code, $persistMetadata): void {
            // Reconsulta sob lock para idempotência sob concorrência.
            if ($order->exists) {
                $fresh = Order::query()->whereKey($order->id)->lockForUpdate()->first();
                if ($fresh !== null) {
                    $order = $fresh;
                    $metadata = is_array($order->metadata) ? $order->metadata : $metadata;
                    if (empty($metadata['coupon_reserved'])
                        || ! empty($metadata['coupon_usage_counted'])
                        || ! empty($metadata['coupon_reservation_released_at'])) {
                        return;
                    }
                    $couponId = (int) ($metadata['coupon_id'] ?? $couponId);
                    $code = trim((string) ($order->coupon_code ?? $code));
                }
            }

            $coupon = null;
            if ($couponId > 0) {
                $coupon = Coupon::query()->whereKey($couponId)->lockForUpdate()->first();
            }
            if ($coupon === null && $code !== '') {
                $coupon = Coupon::forTenant($order->tenant_id)
                    ->whereRaw('LOWER(code) = ?', [strtolower($code)])
                    ->lockForUpdate()
                    ->first();
            }

            if ($coupon !== null && $this->supportsReservedCount()) {
                Coupon::query()
                    ->whereKey($coupon->id)
                    ->where('reserved_count', '>', 0)
                    ->decrement('reserved_count');
            }

            unset($metadata['coupon_reserved'], $metadata['coupon_reserved_at']);
            $metadata['coupon_reservation_released_at'] = now()->toIso8601String();

            if ($persistMetadata && $order->exists) {
                $order->forceFill(['metadata' => $metadata])->saveQuietly();
            } else {
                $order->metadata = $metadata;
            }
        });
    }

    /**
     * Incrementa used_count uma vez por pedido concluído (idempotente).
     * Não falha se cupom estiver “esgotado” após a reserva — pagamento tardio prevalece.
     */
    public function recordUsageFromCompletedOrder(Order $order): void
    {
        $code = trim((string) ($order->coupon_code ?? ''));
        if ($code === '' || $order->status !== 'completed') {
            return;
        }

        $metadata = is_array($order->metadata) ? $order->metadata : [];
        if (! empty($metadata['coupon_usage_counted'])) {
            return;
        }

        $couponId = (int) ($metadata['coupon_id'] ?? 0);
        $coupon = $couponId > 0
            ? Coupon::query()->find($couponId)
            : Coupon::forTenant($order->tenant_id)
                ->whereRaw('LOWER(code) = ?', [strtolower($code)])
                ->first();

        if ($coupon === null) {
            return;
        }

        DB::transaction(function () use ($coupon, $order, $metadata): void {
            /** @var Coupon $locked */
            $locked = Coupon::query()->whereKey($coupon->id)->lockForUpdate()->firstOrFail();

            $freshMeta = is_array($order->fresh()?->metadata) ? $order->fresh()->metadata : $metadata;
            if (! empty($freshMeta['coupon_usage_counted'])) {
                return;
            }

            Coupon::query()->whereKey($locked->id)->increment('used_count');

            if (! empty($freshMeta['coupon_reserved']) && $this->supportsReservedCount()) {
                Coupon::query()
                    ->whereKey($locked->id)
                    ->where('reserved_count', '>', 0)
                    ->decrement('reserved_count');
            }

            $freshMeta['coupon_usage_counted'] = true;
            unset($freshMeta['coupon_reserved']);
            $order->forceFill(['metadata' => $freshMeta])->saveQuietly();
        });
    }

    /**
     * Libera reservas de pedidos pending antigos sem pagamento (anti esgotamento permanente).
     */
    public function releaseExpiredReservations(?Coupon $coupon = null): void
    {
        if (! $this->supportsReservedCount()) {
            return;
        }

        $cutoff = now()->subHours(self::RESERVATION_TTL_HOURS);

        $query = Order::query()
            ->where('status', 'pending')
            ->whereNotNull('coupon_code')
            ->where('created_at', '<', $cutoff)
            ->where(function ($q) {
                $q->where('metadata->coupon_reserved', true)
                    ->orWhere('metadata->coupon_reserved', 'true')
                    ->orWhere('metadata->coupon_reserved', 1);
            });

        if ($coupon !== null) {
            $query->where('tenant_id', $coupon->tenant_id)
                ->whereRaw('LOWER(TRIM(coupon_code)) = ?', [strtolower(trim($coupon->code))]);
        }

        $query->orderBy('id')->limit(50)->get()->each(function (Order $order): void {
            $this->releaseReservationFromOrder($order);
        });
    }

    public function hasAvailability(Coupon $coupon): bool
    {
        if ($coupon->max_uses === null) {
            return true;
        }

        $used = (int) $coupon->used_count;
        $reserved = $this->supportsReservedCount() ? (int) ($coupon->reserved_count ?? 0) : 0;

        return ($used + $reserved) < (int) $coupon->max_uses;
    }

    private function supportsReservedCount(): bool
    {
        static $supported = null;
        if ($supported !== null) {
            return $supported;
        }

        try {
            $supported = Schema::hasColumn('coupons', 'reserved_count');
        } catch (\Throwable) {
            $supported = false;
        }

        return $supported;
    }
}
