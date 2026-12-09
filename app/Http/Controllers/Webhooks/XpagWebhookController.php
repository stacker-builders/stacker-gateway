<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Withdrawal;
use App\Services\Payout\PayoutWebhookGuard;
use App\Support\GatewayInboundWebhookAuth;
use App\Support\GatewayWebhookEventDedup;
use App\Support\PaymentWebhookDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class XpagWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();
        $type = strtolower(trim((string) ($payload['type'] ?? '')));
        $status = strtolower(trim((string) ($payload['status'] ?? '')));
        $currency = strtoupper(trim((string) ($payload['currency'] ?? 'BRL')));

        if ($currency !== '' && $currency !== 'BRL') {
            Log::info('XpagWebhook: ignored non-BRL event', [
                'currency' => $currency,
                'type' => $type,
                'status' => $status,
            ]);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        if (in_array($status, ['med', 'med_closed'], true)) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        $method = strtoupper(trim((string) ($payload['method'] ?? '')));
        if ($method !== '' && $method !== 'PIX') {
            Log::info('XpagWebhook: ignored non-PIX method', [
                'method' => $method,
                'type' => $type,
                'status' => $status,
            ]);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        if ($type === 'cashout') {
            return $this->handleCashout($request, $payload, $status);
        }

        if ($type === 'cashin') {
            $origin = strtolower(trim((string) ($payload['origin'] ?? '')));
            if ($origin === 'static') {
                return response()->json(['received' => true, 'ignored' => true]);
            }

            return $this->handleCashin($request, $payload, $status);
        }

        return response()->json(['received' => true, 'ignored' => true]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleCashin(Request $request, array $payload, string $status): JsonResponse
    {
        $transactionId = trim((string) ($payload['transaction_id'] ?? $payload['request_number'] ?? ''));
        $externalId = trim((string) ($payload['external_id'] ?? ''));

        $order = $this->findOrder($transactionId, $externalId);
        if ($order === null) {
            Log::debug('XpagWebhook: order not found', [
                'gateway_id' => $transactionId,
                'external_id' => $externalId,
                'status' => $status,
            ]);

            return response()->json(['received' => true]);
        }

        if (! GatewayInboundWebhookAuth::verifyXpag($request, $order->tenant_id)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $dedupKey = 'cashin:'.($payload['e2e'] ?? $transactionId ?: $externalId).':'.$status;
        $scope = GatewayWebhookEventDedup::defaultScope((int) $order->tenant_id, 'xpag:tenant:'.$order->tenant_id);
        if (! GatewayWebhookEventDedup::begin('xpag', (string) $dedupKey, $scope)) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        try {
            if (in_array($status, ['confirmed', 'paid'], true)) {
                $id = $transactionId !== '' ? $transactionId : (string) $order->gateway_id;
                if ($id !== '' && ((string) $order->gateway !== 'xpag' || (string) $order->gateway_id !== $id)) {
                    $order->update([
                        'gateway' => 'xpag',
                        'gateway_id' => $id,
                    ]);
                }
                PaymentWebhookDispatcher::dispatch('xpag', $id, 'order.paid', 'paid', $payload);
                GatewayWebhookEventDedup::release('xpag', (string) $dedupKey, $scope);

                return response()->json(['received' => true]);
            }
            GatewayWebhookEventDedup::release('xpag', (string) $dedupKey, $scope);
        } catch (\Throwable $e) {
            GatewayWebhookEventDedup::release('xpag', (string) $dedupKey, $scope, $e->getMessage());
            throw $e;
        }

        return response()->json(['received' => true, 'ignored' => true]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleCashout(Request $request, array $payload, string $status): JsonResponse
    {
        $transactionId = trim((string) ($payload['e2e'] ?? $payload['transaction_id'] ?? ''));
        $externalId = trim((string) ($payload['external_id'] ?? ''));

        $withdrawal = $this->findWithdrawal($transactionId, $externalId);
        if ($withdrawal === null) {
            Log::debug('XpagWebhook: withdrawal not found', [
                'payout_external_id' => $transactionId,
                'external_id' => $externalId,
                'status' => $status,
            ]);

            return response()->json(['received' => true]);
        }

        if (! GatewayInboundWebhookAuth::verifyXpag($request, $withdrawal->tenant_id)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $dedupKey = 'cashout:'.($payload['e2e'] ?? $transactionId ?: $externalId).':'.$status.':'.$withdrawal->id;
        $scope = GatewayWebhookEventDedup::defaultScope((int) $withdrawal->tenant_id, 'xpag:tenant:'.$withdrawal->tenant_id);
        if (! GatewayWebhookEventDedup::begin('xpag', (string) $dedupKey, $scope)) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        $claimed = in_array($status, ['completed', 'paid', 'success'], true)
            ? 'paid'
            : ($status === 'failed' ? 'failed' : '');

        if ($claimed === '') {
            GatewayWebhookEventDedup::release('xpag', (string) $dedupKey, $scope);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        try {
            $reason = trim((string) ($payload['fail_reason'] ?? 'Payout XPag falhou (webhook failed).'));
            $result = PayoutWebhookGuard::applyConfirmedStatus(
                $withdrawal->fresh(),
                'xpag',
                $claimed,
                $reason,
                [
                    'amount' => $payload['amount'] ?? null,
                    'currency' => $payload['currency'] ?? 'BRL',
                ]
            );
            if (! empty($result['applied']) || ($result['result'] ?? null) === 'rejected') {
                GatewayWebhookEventDedup::complete('xpag', (string) $dedupKey, scope: $scope);
            } else {
                GatewayWebhookEventDedup::release('xpag', (string) $dedupKey, $scope);
            }
        } catch (\Throwable $e) {
            GatewayWebhookEventDedup::release('xpag', (string) $dedupKey, $scope, $e->getMessage());
            throw $e;
        }

        return response()->json([
            'received' => true,
            'applied' => $result['applied'],
            'result' => $result['result'],
        ]);
    }

    private function findOrder(string $transactionId, string $externalId): ?Order
    {
        if ($transactionId !== '') {
            $byTx = Order::query()
                ->where('gateway', 'xpag')
                ->where('gateway_id', $transactionId)
                ->first();
            if ($byTx !== null) {
                return $byTx;
            }
        }

        if ($externalId !== '') {
            $byMeta = Order::query()
                ->where('metadata->xpag_external_id', $externalId)
                ->first();
            if ($byMeta !== null) {
                return $byMeta;
            }
        }

        if ($externalId !== '' && ctype_digit($externalId)) {
            return Order::query()
                ->where('id', (int) $externalId)
                ->where(function ($query) {
                    $query->where('gateway', 'xpag')->orWhereNull('gateway');
                })
                ->first();
        }

        return null;
    }

    private function findWithdrawal(string $transactionId, string $externalId): ?Withdrawal
    {
        if ($transactionId !== '') {
            $byTx = Withdrawal::query()
                ->where('payout_provider', 'xpag')
                ->where('payout_external_id', $transactionId)
                ->first();
            if ($byTx !== null) {
                return $byTx;
            }
        }

        if ($externalId !== '') {
            $byExt = Withdrawal::query()
                ->where('payout_provider', 'xpag')
                ->where('payout_external_id', $externalId)
                ->first();
            if ($byExt !== null) {
                return $byExt;
            }

            if (ctype_digit($externalId)) {
                return Withdrawal::query()
                    ->where('payout_provider', 'xpag')
                    ->where('id', (int) $externalId)
                    ->first();
            }
        }

        return null;
    }
}
