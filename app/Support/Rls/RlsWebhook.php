<?php

namespace App\Support\Rls;

use Illuminate\Support\Facades\DB;

/**
 * Resolução mínima de credencial pós-identificação de gateway (sem expor secrets).
 * tenant_id do payload do webhook NÃO estabelece contexto.
 */
class RlsWebhook
{
    /**
     * @return array{credential_id: int, tenant_id: int|null, gateway_slug: string, is_enabled: bool}|null
     */
    public static function resolveCredentialTenant(string $gatewaySlug, int $credentialId): ?array
    {
        if ($credentialId <= 0 || $gatewaySlug === '') {
            return null;
        }

        if (RlsContext::enabled() && DB::getDriverName() === 'pgsql') {
            try {
                $row = DB::selectOne(
                    'SELECT credential_id, tenant_id, gateway_slug, is_enabled FROM rls_lab.resolve_gateway_credential_tenant(?, ?)',
                    [$gatewaySlug, $credentialId]
                );
                if ($row) {
                    return [
                        'credential_id' => (int) $row->credential_id,
                        'tenant_id' => $row->tenant_id !== null ? (int) $row->tenant_id : null,
                        'gateway_slug' => (string) $row->gateway_slug,
                        'is_enabled' => (bool) $row->is_enabled,
                    ];
                }
            } catch (\Throwable $e) {
                if ((bool) config('getfy.rls.require_lab_sentinel', false)) {
                    throw $e;
                }
            }
        }

        $row = DB::table('gateway_credentials')
            ->where('id', $credentialId)
            ->where('gateway_slug', $gatewaySlug)
            ->where('is_enabled', true)
            ->first(['id', 'tenant_id', 'gateway_slug', 'is_enabled']);

        if (! $row) {
            return null;
        }

        return [
            'credential_id' => (int) $row->id,
            'tenant_id' => $row->tenant_id !== null ? (int) $row->tenant_id : null,
            'gateway_slug' => (string) $row->gateway_slug,
            'is_enabled' => (bool) $row->is_enabled,
        ];
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withOrderTenant(int $tenantId, callable $callback): mixed
    {
        if ($tenantId <= 0) {
            throw new \InvalidArgumentException('Webhook: tenant do pedido inválido.');
        }

        return RlsContext::runAsTenant($tenantId, $callback);
    }

    /**
     * Lookup mínimo pré-contexto (sem PII além de ids).
     *
     * @return array{order_id: int, tenant_id: int}|null
     */
    public static function resolveOrderByGatewayTransaction(string $gatewaySlug, string $transactionId): ?array
    {
        $gatewaySlug = trim($gatewaySlug);
        $transactionId = trim($transactionId);
        if ($gatewaySlug === '' || $transactionId === '') {
            return null;
        }

        if (RlsContext::enabled() && DB::getDriverName() === 'pgsql') {
            try {
                $row = DB::selectOne(
                    'SELECT order_id, tenant_id FROM rls_lab.resolve_order_by_gateway_tx(?, ?)',
                    [$gatewaySlug, $transactionId]
                );
                if ($row && $row->tenant_id !== null) {
                    return [
                        'order_id' => (int) $row->order_id,
                        'tenant_id' => (int) $row->tenant_id,
                    ];
                }
            } catch (\Throwable $e) {
                if ((bool) config('getfy.rls.require_lab_sentinel', false)) {
                    throw $e;
                }
            }
        }

        $row = DB::table('orders')
            ->where('gateway', $gatewaySlug)
            ->where('gateway_id', $transactionId)
            ->whereNotNull('tenant_id')
            ->first(['id', 'tenant_id']);

        if (! $row) {
            return null;
        }

        return [
            'order_id' => (int) $row->id,
            'tenant_id' => (int) $row->tenant_id,
        ];
    }
}
