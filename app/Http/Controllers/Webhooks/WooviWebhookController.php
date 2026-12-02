<?php

namespace App\Http\Controllers\Webhooks;

use App\Gateways\Woovi\WooviDriver;
use App\Http\Controllers\Controller;
use App\Models\GatewayCredential;
use App\Models\MedDispute;
use App\Models\Order;
use App\Services\PlatformOrderAdminService;
use App\Services\Woovi\WooviMedService;
use App\Support\GatewayInboundWebhookAuth;
use App\Support\PaymentWebhookDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WooviWebhookController extends Controller
{
    /**
     * Webhook Woovi/OpenPix na mesma URL.
     * Pagamento: OPENPIX:CHARGE_COMPLETED.
     * MED: OPENPIX:DISPUTE_*.
     * Estorno da cobrança: PIX_TRANSACTION_REFUND_SENT_* e OPENPIX:TRANSACTION_REFUND_RECEIVED.
     */
    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();
        $event = $this->eventName($payload);

        if ($this->isDisputeEvent($event)) {
            return $this->handleDispute($request, $event, $payload);
        }

        if ($this->isRefundEvent($event)) {
            return $this->handleRefund($request, $event, $payload);
        }

        $charge = $this->extractCharge($payload);
        if ($charge === null) {
            // No cadastro, a Woovi envia só { data_criacao, event } e exige HTTP 200.
            return response()->json([]);
        }

        $transactionId = $this->extractChargeTransactionId($charge);
        if ($transactionId === null || $transactionId === '') {
            return response()->json(['message' => 'transaction id required'], 400);
        }

        $statusRaw = $charge['status'] ?? $payload['status'] ?? null;
        $status = is_string($statusRaw) ? strtoupper(trim($statusRaw)) : '';
        $isPaid = in_array($status, ['COMPLETED', 'PAID'], true)
            || str_contains($event, 'CHARGE_COMPLETED');

        if (! $isPaid) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        $order = $this->findOrder($payload, $charge);
        if ($order === null) {
            return response()->json(['message' => 'Order not found'], 404);
        }

        if (! GatewayInboundWebhookAuth::verifyWoovi($request, $order->tenant_id)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $this->rememberPixIdentifiers($order, $payload, $charge);

        PaymentWebhookDispatcher::dispatch('woovi', (string) $order->gateway_id, 'order.paid', 'paid', $payload);

        return response()->json(['received' => true]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleDispute(Request $request, string $event, array $payload): JsonResponse
    {
        $order = $this->findOrder($payload);
        if ($order === null) {
            Log::info('WooviWebhook: pedido não encontrado para MED', ['event' => $event]);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        if (! GatewayInboundWebhookAuth::verifyWoovi($request, $order->tenant_id)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        try {
            app(WooviMedService::class)->handleWebhookEvent($event, $payload, $order);
        } catch (\Throwable $e) {
            Log::warning('WooviWebhook: falha ao processar MED', [
                'event' => $event,
                'order_id' => $order->id,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return response()->json(['message' => 'MED processing failed'], 500);
        }

        return response()->json(['received' => true]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleRefund(Request $request, string $event, array $payload): JsonResponse
    {
        $order = $this->findOrder($payload);
        if ($order === null) {
            Log::info('WooviWebhook: pedido não encontrado para reembolso', ['event' => $event]);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        if (! GatewayInboundWebhookAuth::verifyWoovi($request, $order->tenant_id)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if ($event === 'PIX_TRANSACTION_REFUND_SENT_REJECTED') {
            $reason = $payload['error'] ?? null;
            PlatformOrderAdminService::abortPendingGatewayRefund($order, [
                'woovi_refund_status' => 'rejected',
                'woovi_refund_error' => is_string($reason) ? mb_substr(trim($reason), 0, 280) : null,
            ]);

            return response()->json(['received' => true]);
        }

        if ($this->isPartialRefund($payload)) {
            $meta = is_array($order->metadata) ? $order->metadata : [];
            $meta['woovi_refund_partial'] = true;
            $order->update(['metadata' => $meta]);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        PlatformOrderAdminService::applyGatewayRefund($order->fresh());

        return response()->json(['received' => true]);
    }

    private function eventName(array $payload): string
    {
        $event = $payload['event'] ?? $payload['type'] ?? '';

        return is_string($event) ? strtoupper(trim($event)) : '';
    }

    private function isDisputeEvent(string $event): bool
    {
        return str_starts_with($event, 'OPENPIX:DISPUTE_');
    }

    private function isRefundEvent(string $event): bool
    {
        return in_array($event, [
            'PIX_TRANSACTION_REFUND_SENT_CONFIRMED',
            'PIX_TRANSACTION_REFUND_SENT_REJECTED',
            'OPENPIX:TRANSACTION_REFUND_RECEIVED',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isPartialRefund(array $payload): bool
    {
        foreach (['refundTransaction', 'pix'] as $key) {
            $node = $payload[$key] ?? null;
            if (is_array($node) && ($node['partial'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $charge
     */
    private function findOrder(array $payload, ?array $charge = null): ?Order
    {
        $charge ??= $this->extractCharge($payload);
        $ids = $this->candidateIds($payload, $charge);
        if ($ids === []) {
            return null;
        }

        $order = Order::query()
            ->where('gateway', 'woovi')
            ->where(function ($query) use ($ids) {
                $query->whereIn('gateway_id', $ids);
                foreach ($ids as $id) {
                    $query->orWhere('metadata->woovi_end_to_end_id', $id)
                        ->orWhere('metadata->end_to_end_id', $id)
                        ->orWhere('metadata->woovi_correlation_id', $id);
                }
            })
            ->first();

        if ($order !== null) {
            return $order;
        }

        $order = $this->findOrderByTransactionLookup($payload);
        if ($order !== null) {
            return $order;
        }

        $e2e = $this->endToEndId($payload);
        if ($e2e === '') {
            return null;
        }

        $dispute = MedDispute::query()
            ->where('cajupay_dispute_id', WooviMedService::REMOTE_ID_PREFIX.$e2e)
            ->first();

        return $dispute?->order;
    }

    /**
     * Pedidos pagos antes de guardarmos o endToEndId: a Woovi devolve a cobrança pelo E2E.
     *
     * @param  array<string, mixed>  $payload
     */
    private function findOrderByTransactionLookup(array $payload): ?Order
    {
        $endToEndId = $this->endToEndId($payload);
        if ($endToEndId === '') {
            return null;
        }

        $credential = GatewayCredential::resolveForPayment(null, 'woovi');
        if ($credential === null) {
            return null;
        }

        $ids = (new WooviDriver)->chargeLookupIdsByEndToEnd($endToEndId, $credential->getDecryptedCredentials());
        if ($ids === []) {
            return null;
        }

        $order = Order::query()
            ->where('gateway', 'woovi')
            ->whereIn('gateway_id', $ids)
            ->first();
        if ($order === null) {
            return null;
        }

        $meta = is_array($order->metadata) ? $order->metadata : [];
        if (($meta['woovi_end_to_end_id'] ?? '') !== $endToEndId) {
            $meta['woovi_end_to_end_id'] = $endToEndId;
            $meta['end_to_end_id'] = $endToEndId;
            $order->update(['metadata' => $meta]);
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $charge
     */
    private function rememberPixIdentifiers(Order $order, array $payload, array $charge): void
    {
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $dirty = false;

        $e2e = $this->endToEndId($payload);
        if ($e2e !== '' && ($meta['woovi_end_to_end_id'] ?? '') !== $e2e) {
            $meta['woovi_end_to_end_id'] = $e2e;
            $meta['end_to_end_id'] = $e2e;
            $dirty = true;
        }

        $correlation = $charge['correlationID'] ?? $charge['correlationId'] ?? null;
        $correlation = is_string($correlation) ? trim($correlation) : '';
        if ($correlation !== '' && ($meta['woovi_correlation_id'] ?? '') !== $correlation) {
            $meta['woovi_correlation_id'] = $correlation;
            $dirty = true;
        }

        if ($dirty) {
            $order->update(['metadata' => $meta]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $charge
     * @return list<string>
     */
    private function candidateIds(array $payload, ?array $charge): array
    {
        $ids = [];
        $push = function (mixed $value) use (&$ids): void {
            if (is_string($value)) {
                $value = trim($value);
                if ($value !== '') {
                    $ids[] = $value;
                }
            } elseif (is_int($value) || is_float($value)) {
                $ids[] = (string) $value;
            }
        };

        if (is_array($charge)) {
            foreach (['transactionID', 'transactionId', 'globalID', 'globalId', 'correlationID', 'correlationId', 'id'] as $key) {
                $push($charge[$key] ?? null);
            }
        }

        $push($this->endToEndId($payload));

        $original = $payload['originalTransaction'] ?? null;
        if (is_array($original)) {
            $push($original['endToEndId'] ?? $original['end_to_end_id'] ?? null);
            $push($original['transactionID'] ?? $original['transactionId'] ?? null);
            $push($original['globalID'] ?? $original['globalId'] ?? null);
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function endToEndId(array $payload): string
    {
        $paths = [
            'dispute.endToEndId',
            'dispute.end_to_end_id',
            'pix.raw.endToEndId',
            'pix.endToEndId',
            'pix.raw.end_to_end_id',
            'charge.endToEndId',
            'originalTransaction.endToEndId',
        ];

        foreach ($paths as $path) {
            $value = data_get($payload, $path);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function extractCharge(array $payload): ?array
    {
        foreach (['charge', 'pix.charge', 'data.charge', 'data.pix.charge'] as $path) {
            $charge = data_get($payload, $path);
            if (is_array($charge) && $charge !== []) {
                return $charge;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $charge
     */
    private function extractChargeTransactionId(array $charge): ?string
    {
        foreach (['transactionID', 'transactionId', 'globalID', 'globalId', 'id', 'correlationID', 'correlationId'] as $key) {
            $value = $charge[$key] ?? null;
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
        }

        return null;
    }
}
