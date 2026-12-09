<?php

namespace App\Support\Rls;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Bootstrap de checkout público: resolve produto (server-side) e só então estabelece contexto.
 * Descobrir tenant ≠ autorização ampla; DML subsequente deve permanecer no tenant resolvido.
 */
class RlsCheckout
{
    /**
     * @return array{product_id: string, tenant_id: int, name: string, price: float}|null
     */
    public static function resolveProductByCheckoutSlug(string $slug): ?array
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }

        if (RlsContext::enabled() && DB::getDriverName() === 'pgsql') {
            RlsLabGuard::assertAllowed();
            try {
                $row = DB::selectOne(
                    'SELECT product_id, tenant_id, name, price FROM rls_lab.resolve_checkout_product(?)',
                    [$slug]
                );
                if ($row && $row->tenant_id !== null) {
                    return [
                        'product_id' => (string) $row->product_id,
                        'tenant_id' => (int) $row->tenant_id,
                        'name' => (string) $row->name,
                        'price' => (float) $row->price,
                    ];
                }
            } catch (\Throwable $e) {
                // Função ausente (instalação sem lab SQL) — fallback Eloquent abaixo se flag off exigiria;
                // com experimental on + require sentinel, falha.
                if ((bool) config('getfy.rls.require_lab_sentinel', false)) {
                    throw $e;
                }
            }
        }

        $product = Product::query()
            ->where('checkout_slug', $slug)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where('admin_blocked', false)
            ->whereNotNull('tenant_id')
            ->first(['id', 'tenant_id', 'name', 'price']);

        if (! $product) {
            return null;
        }

        return [
            'product_id' => (string) $product->id,
            'tenant_id' => (int) $product->tenant_id,
            'name' => (string) $product->name,
            'price' => (float) $product->price,
        ];
    }

    /**
     * @template T
     * @param  callable(Product): T  $callback
     * @return T
     */
    public static function withProductContext(Product $product, callable $callback): mixed
    {
        $tenantId = (int) ($product->tenant_id ?? 0);
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Checkout: produto sem tenant_id confiável.');
        }

        return RlsContext::runAsTenant($tenantId, function () use ($callback, $product) {
            return $callback($product);
        });
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withResolvedSlug(string $checkoutSlug, callable $callback): mixed
    {
        $resolved = self::resolveProductByCheckoutSlug($checkoutSlug);
        if ($resolved === null) {
            throw new InvalidArgumentException('Checkout: produto não encontrado.');
        }

        return RlsContext::runAsTenant($resolved['tenant_id'], $callback);
    }
}
