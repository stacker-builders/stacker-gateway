<?php

namespace App\Support;

use App\Models\GatewayWebhookEventReceipt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Deduplicação de eventos inbound com estados begin -> complete | release.
 *
 * P0.7:
 * - Garantia definitiva via SQL (gateway_webhook_event_receipts), segura para multi-worker/replica.
 * - Cache/arquivo local ficam apenas para retrocompatibilidade de leitura em eventos antigos.
 * - begin usa lease (processing_until) com recuperação de claims abandonados.
 *
 * Escopo de idempotência: gateway + tenant_scope + account_scope + idempotency_key.
 */
final class GatewayWebhookEventDedup
{
    private const PROCESSING_TTL = 120;
    private const COMPLETED_TTL = 86400 * 7;
    private const DRIVER_SQL = 'sql';
    private const DRIVER_LEGACY = 'legacy';

    /**
     * Tentativas ativas neste processo PHP (worker). Impede complete/release após steal do lease.
     *
     * @var array<string, int>
     */
    private static array $activeAttempts = [];

    /**
     * @deprecated Use begin/complete/release. Mantido: begin+complete atômico (legado de testes).
     */
    public static function claim(string $gateway, string $eventKey, int $ttlSeconds = 86400 * 7, array $scope = []): bool
    {
        if (! self::begin($gateway, $eventKey, $scope)) {
            return false;
        }
        self::complete($gateway, $eventKey, $ttlSeconds, $scope);

        return true;
    }

    /**
     * @return bool true se pode processar; false se já concluído ou em processamento
     */
    public static function begin(string $gateway, string $eventKey, array $scope = []): bool
    {
        $payload = self::sqlPayload($gateway, $eventKey, $scope);
        if ($payload === null) {
            return true;
        }

        if (self::driver() === self::DRIVER_SQL) {
            return self::beginSql($payload);
        }

        return self::beginLegacy($gateway, $eventKey);
    }

    public static function complete(string $gateway, string $eventKey, int $ttlSeconds = self::COMPLETED_TTL, array $scope = []): void
    {
        $payload = self::sqlPayload($gateway, $eventKey, $scope);
        if ($payload === null) {
            return;
        }

        if (self::driver() === self::DRIVER_SQL) {
            self::completeSql($payload);

            return;
        }

        self::completeLegacy($gateway, $eventKey, $ttlSeconds);
    }

    public static function release(string $gateway, string $eventKey, array $scope = [], ?string $error = null): void
    {
        $payload = self::sqlPayload($gateway, $eventKey, $scope);
        if ($payload === null) {
            return;
        }

        if (self::driver() === self::DRIVER_SQL) {
            self::releaseSql($payload, $error);

            return;
        }

        self::releaseLegacy($gateway, $eventKey);
    }

    public static function isCompleted(string $gateway, string $eventKey, array $scope = []): bool
    {
        $payload = self::sqlPayload($gateway, $eventKey, $scope);
        if ($payload === null) {
            return false;
        }

        if (self::driver() === self::DRIVER_SQL) {
            return self::isCompletedSql($payload);
        }

        return self::isCompletedLegacy($gateway, $eventKey);
    }

    /**
     * @return array{processing: string, completed: string, hash: string}|null
     */
    public static function tenantScope(?int $tenantId): string
    {
        return $tenantId !== null && $tenantId > 0 ? 'tenant:'.$tenantId : 'platform';
    }

    public static function defaultScope(?int $tenantId = null, ?string $accountScope = null): array
    {
        return [
            'tenant_scope' => self::tenantScope($tenantId),
            'account_scope' => self::normalizeAccountScope($accountScope),
        ];
    }

    public static function pruneCompleted(int $days = 90): int
    {
        if (self::driver() !== self::DRIVER_SQL) {
            return 0;
        }

        $cutoff = now()->subDays(max(1, $days));

        return GatewayWebhookEventReceipt::query()
            ->where('status', GatewayWebhookEventReceipt::STATUS_COMPLETED)
            ->whereNotNull('completed_at')
            ->where('completed_at', '<', $cutoff)
            ->delete();
    }

    private static function driver(): string
    {
        $configured = strtolower(trim((string) env('GATEWAY_WEBHOOK_DEDUP_DRIVER', self::DRIVER_SQL)));
        if ($configured !== self::DRIVER_SQL) {
            return self::DRIVER_LEGACY;
        }

        try {
            if (! Schema::hasTable('gateway_webhook_event_receipts')) {
                return self::DRIVER_LEGACY;
            }
        } catch (\Throwable) {
            return self::DRIVER_LEGACY;
        }

        return self::DRIVER_SQL;
    }

    /**
     * @return array{gateway: string, tenant_scope: string, account_scope: string, event_key: string, idempotency_key: string}|null
     */
    private static function sqlPayload(string $gateway, string $eventKey, array $scope): ?array
    {
        $gateway = strtolower(trim($gateway));
        $eventKey = trim($eventKey);
        if ($gateway === '' || $eventKey === '') {
            return null;
        }

        $tenantScope = trim((string) ($scope['tenant_scope'] ?? ''));
        if ($tenantScope === '') {
            $tenantScope = self::tenantScope(isset($scope['tenant_id']) ? (int) $scope['tenant_id'] : null);
        }
        $accountScope = self::normalizeAccountScope((string) ($scope['account_scope'] ?? 'default'));

        $idempotencyKey = hash('sha256', $eventKey);

        return [
            'gateway' => $gateway,
            'tenant_scope' => $tenantScope,
            'account_scope' => $accountScope,
            'event_key' => mb_substr($eventKey, 0, 255),
            'idempotency_key' => $idempotencyKey,
        ];
    }

    private static function normalizeAccountScope(?string $accountScope): string
    {
        $raw = strtolower(trim((string) $accountScope));
        if ($raw === '') {
            return 'default';
        }

        return mb_substr($raw, 0, 128);
    }

    /**
     * @param  array{gateway: string, tenant_scope: string, account_scope: string, event_key: string, idempotency_key: string}  $payload
     */
    private static function attemptMapKey(array $payload): string
    {
        return $payload['gateway'].'|'.$payload['tenant_scope'].'|'.$payload['account_scope'].'|'.$payload['idempotency_key'];
    }

    private static function beginSql(array $payload): bool
    {
        // Compatibilidade de transição: evento concluído no legado também bloqueia reprocessamento.
        if (self::isCompletedLegacy($payload['gateway'], $payload['event_key'])) {
            return false;
        }

        $now = now();
        $leaseUntil = $now->copy()->addSeconds(self::PROCESSING_TTL);
        $mapKey = self::attemptMapKey($payload);

        try {
            $attempt = DB::transaction(function () use ($payload, $now, $leaseUntil) {
                $row = GatewayWebhookEventReceipt::query()
                    ->where('gateway', $payload['gateway'])
                    ->where('tenant_scope', $payload['tenant_scope'])
                    ->where('account_scope', $payload['account_scope'])
                    ->where('idempotency_key', $payload['idempotency_key'])
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    GatewayWebhookEventReceipt::query()->create([
                        'gateway' => $payload['gateway'],
                        'tenant_scope' => $payload['tenant_scope'],
                        'account_scope' => $payload['account_scope'],
                        'idempotency_key' => $payload['idempotency_key'],
                        'event_key' => $payload['event_key'],
                        'status' => GatewayWebhookEventReceipt::STATUS_PROCESSING,
                        'attempt_count' => 1,
                        'processing_until' => $leaseUntil,
                    ]);

                    return 1;
                }

                if ($row->status === GatewayWebhookEventReceipt::STATUS_COMPLETED) {
                    return 0;
                }

                if ($row->status === GatewayWebhookEventReceipt::STATUS_PROCESSING
                    && $row->processing_until instanceof Carbon
                    && $row->processing_until->greaterThan($now)) {
                    return 0;
                }

                $row->status = GatewayWebhookEventReceipt::STATUS_PROCESSING;
                $row->processing_until = $leaseUntil;
                $row->attempt_count = max(0, (int) $row->attempt_count) + 1;
                $row->last_error = null;
                $row->event_key = $payload['event_key'];
                $row->save();

                return (int) $row->attempt_count;
            }, 3);

            if ($attempt < 1) {
                unset(self::$activeAttempts[$mapKey]);

                return false;
            }

            self::$activeAttempts[$mapKey] = $attempt;

            return true;
        } catch (QueryException $e) {
            if (! self::isDuplicateKey($e)) {
                throw $e;
            }
            unset(self::$activeAttempts[$mapKey]);

            return false;
        }
    }

    /**
     * @param  array{gateway: string, tenant_scope: string, account_scope: string, event_key: string, idempotency_key: string}  $payload
     */
    private static function completeSql(array $payload): void
    {
        $mapKey = self::attemptMapKey($payload);
        $expectedAttempt = self::$activeAttempts[$mapKey] ?? null;

        // Sem begin local neste processo: recusa (worker antigo / processo reciclado não conclui lease alheio).
        if ($expectedAttempt === null) {
            Log::warning('gateway_webhook_dedup.complete_without_local_lease', [
                'gateway' => $payload['gateway'],
                'idempotency_key' => $payload['idempotency_key'],
            ]);

            return;
        }

        GatewayWebhookEventReceipt::query()
            ->where('gateway', $payload['gateway'])
            ->where('tenant_scope', $payload['tenant_scope'])
            ->where('account_scope', $payload['account_scope'])
            ->where('idempotency_key', $payload['idempotency_key'])
            ->where('status', GatewayWebhookEventReceipt::STATUS_PROCESSING)
            ->where('attempt_count', $expectedAttempt)
            ->update([
                'status' => GatewayWebhookEventReceipt::STATUS_COMPLETED,
                'completed_at' => now(),
                'processing_until' => null,
                'event_key' => $payload['event_key'],
                'updated_at' => now(),
            ]);

        unset(self::$activeAttempts[$mapKey]);
    }

    /**
     * @param  array{gateway: string, tenant_scope: string, account_scope: string, event_key: string, idempotency_key: string}  $payload
     */
    private static function releaseSql(array $payload, ?string $error = null): void
    {
        $mapKey = self::attemptMapKey($payload);
        $expectedAttempt = self::$activeAttempts[$mapKey] ?? null;

        $query = GatewayWebhookEventReceipt::query()
            ->where('gateway', $payload['gateway'])
            ->where('tenant_scope', $payload['tenant_scope'])
            ->where('account_scope', $payload['account_scope'])
            ->where('idempotency_key', $payload['idempotency_key'])
            ->where('status', GatewayWebhookEventReceipt::STATUS_PROCESSING);

        if ($expectedAttempt !== null) {
            $query->where('attempt_count', $expectedAttempt);
        }

        $query->update([
            'status' => GatewayWebhookEventReceipt::STATUS_RELEASED,
            'processing_until' => null,
            'last_error' => $error !== null ? mb_substr($error, 0, 2000) : null,
            'updated_at' => now(),
        ]);

        unset(self::$activeAttempts[$mapKey]);
    }

    /**
     * @param  array{gateway: string, tenant_scope: string, account_scope: string, event_key: string, idempotency_key: string}  $payload
     */
    private static function isCompletedSql(array $payload): bool
    {
        return GatewayWebhookEventReceipt::query()
            ->where('gateway', $payload['gateway'])
            ->where('tenant_scope', $payload['tenant_scope'])
            ->where('account_scope', $payload['account_scope'])
            ->where('idempotency_key', $payload['idempotency_key'])
            ->where('status', GatewayWebhookEventReceipt::STATUS_COMPLETED)
            ->exists();
    }

    private static function isDuplicateKey(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        if ($sqlState === '23505' || $sqlState === '23000') {
            return true;
        }

        return str_contains(strtolower($e->getMessage()), 'duplicate');
    }

    private static function beginLegacy(string $gateway, string $eventKey): bool
    {
        $keys = self::legacyKeys($gateway, $eventKey);
        if ($keys === null) {
            return true;
        }

        if (self::isCompletedLegacy($gateway, $eventKey)) {
            return false;
        }

        return Cache::add($keys['processing'], 1, now()->addSeconds(self::PROCESSING_TTL));
    }

    private static function completeLegacy(string $gateway, string $eventKey, int $ttlSeconds = self::COMPLETED_TTL): void
    {
        $keys = self::legacyKeys($gateway, $eventKey);
        if ($keys === null) {
            return;
        }

        $ttl = max(60, $ttlSeconds);
        Cache::put($keys['completed'], 1, now()->addSeconds($ttl));
        Cache::forget($keys['processing']);
        self::writeDurableDone($keys['hash']);
    }

    private static function releaseLegacy(string $gateway, string $eventKey): void
    {
        $keys = self::legacyKeys($gateway, $eventKey);
        if ($keys === null) {
            return;
        }

        Cache::forget($keys['processing']);
    }

    private static function isCompletedLegacy(string $gateway, string $eventKey): bool
    {
        $keys = self::legacyKeys($gateway, $eventKey);
        if ($keys === null) {
            return false;
        }

        if (Cache::has($keys['completed'])) {
            return true;
        }

        return self::durableDoneExists($keys['hash']);
    }

    /**
     * @return array{processing: string, completed: string, hash: string}|null
     */
    private static function legacyKeys(string $gateway, string $eventKey): ?array
    {
        $gateway = strtolower(trim($gateway));
        $eventKey = trim($eventKey);
        if ($gateway === '' || $eventKey === '') {
            return null;
        }

        $hash = hash('sha256', $gateway.'|'.$eventKey);

        return [
            'processing' => 'gw_webhook_proc:'.$gateway.':'.$hash,
            'completed' => 'gw_webhook_done:'.$gateway.':'.$hash,
            'hash' => $hash,
        ];
    }

    private static function durableDir(): string
    {
        $dir = storage_path('app/private/webhook-dedup');
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        return $dir;
    }

    private static function writeDurableDone(string $hash): void
    {
        try {
            $path = self::durableDir().DIRECTORY_SEPARATOR.$hash.'.done';
            $fh = @fopen($path, 'c');
            if ($fh === false) {
                return;
            }
            try {
                if (flock($fh, LOCK_EX)) {
                    ftruncate($fh, 0);
                    fwrite($fh, (string) time());
                    fflush($fh);
                    flock($fh, LOCK_UN);
                }
            } finally {
                fclose($fh);
            }
        } catch (\Throwable $e) {
            Log::debug('GatewayWebhookEventDedup: falha ao persistir done', [
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);
        }
    }

    private static function durableDoneExists(string $hash): bool
    {
        $path = self::durableDir().DIRECTORY_SEPARATOR.$hash.'.done';

        return is_file($path);
    }
}
