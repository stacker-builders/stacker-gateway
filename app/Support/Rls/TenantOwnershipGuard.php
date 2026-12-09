<?php

namespace App\Support\Rls;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Residual P3.2/P3.5: impede product_id de outro tenant no mesmo registro.
 * Defesa na camada app (FK composta lab é complementar).
 *
 * P3.5/homolog: em PostgreSQL compara via texto (evita cast uuid abortar TX).
 * Em SQLite/MySQL usa where normal + trim do valor.
 */
class TenantOwnershipGuard
{
    public static function assertProductBelongsToTenant(?string $productId, ?int $tenantId, string $context = 'model'): void
    {
        if ($productId === null || $tenantId === null || $tenantId <= 0) {
            return;
        }

        $productId = trim($productId);
        if ($productId === '') {
            return;
        }

        $query = DB::table('products');
        if (DB::getDriverName() === 'pgsql') {
            // Evita bind implícito para uuid (22P02 → 25P02) com ids legados/sintéticos.
            $productTenant = $query->whereRaw('trim(both FROM id::text) = ?', [$productId])->value('tenant_id');
        } else {
            $productTenant = $query->where('id', $productId)->value('tenant_id');
        }

        if (RlsContext::enabled() && $productTenant === null) {
            throw new InvalidArgumentException("{$context}: product_id pertence a outro tenant ou é inacessível.");
        }
        if ($productTenant === null) {
            throw new InvalidArgumentException("{$context}: produto inexistente.");
        }
        if ((int) $productTenant !== (int) $tenantId) {
            throw new InvalidArgumentException("{$context}: product_id pertence a outro tenant.");
        }
    }

    public static function assertModelProductOwnership(Model $model, string $productAttr = 'product_id', string $tenantAttr = 'tenant_id'): void
    {
        $productId = $model->getAttribute($productAttr);
        $tenantId = $model->getAttribute($tenantAttr);
        if ($productId === null || $tenantId === null) {
            return;
        }
        if (! $model->isDirty($productAttr) && ! $model->isDirty($tenantAttr) && $model->exists) {
            return;
        }

        self::assertProductBelongsToTenant(
            is_string($productId) || is_numeric($productId) ? trim((string) $productId) : null,
            is_numeric($tenantId) ? (int) $tenantId : null,
            $model::class
        );
    }
}
