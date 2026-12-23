<?php

namespace App\Http\Controllers\Webhooks;

use App\Gateways\GatewayRegistry;
use App\Gateways\PushinPay\PushinPayDriver;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\Withdrawal;
use App\Services\Payout\PayoutWebhookGuard;
use App\Services\PushinPay\PushinPayMedService;
use App\Services\PushinPay\PushinPayRecurringChargeService;
use App\Support\GatewayInboundWebhookAuth;
use App\Support\GatewayPaymentCredentials;
use App\Support\GatewayWebhookEventDedup;
use App\Support\PaymentWebhookDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PushinPayWebhookController extends Controller
{
    /**
     * POST /webhooks/gateways/pushinpay.
     * O status que libera o pedido é o da API, não o corpo do aviso.
     */
    public function handle(Request $request): JsonResponse
    {
        $event = strtolower(trim((string) $request->input('event', '')));
        if ($event !== '' && str_starts_with($event, 'med_')) {
            return $this->handleMed($request, $event);
        }

        $transactionId = trim((string) $request->input('id', ''));
        if ($transactionId === '') {
            return response()->json(['received' => true]);
        }

        $withdrawal = Withdrawal::query()
            ->where('payout_provider', 'pushinpay')
            ->where('payout_external_id', $transactionId)
            ->first();
        if ($withdrawal !== null) {
            return $this->handleCashOut($request, $withdrawal, $transactionId);
        }

        $order = Order::query()
            ->where('gateway', 'pushinpay')
            ->where('gateway_id', $transactionId)
            ->first();

        $tenantId = $order?->tenant_id;
        if ($tenantId === null) {
            $subscriptionId = trim((string) $request->input('subscription_id', ''));
            if ($subscriptionId !== '') {
                $tenantId = Subscription::query()
                    ->where('gateway_subscription_id', $subscriptionId)
                    ->value('tenant_id');
            }
        }
        if ($order === null && $tenantId === null) {
            Log::debug('PushinPayWebhook: order not found', ['gateway_id' => $transactionId]);

            return response()->json(['received' => true]);
        }

        if (! GatewayInboundWebhookAuth::verifyPushinPay($request, $tenantId !== null ? (int) $tenantId : null)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $credentials = GatewayPaymentCredentials::resolve($tenantId !== null ? (int) $tenantId : null, 'pushinpay', $order);
        $driver = GatewayRegistry::driver('pushinpay');
        if ($credentials === null || ! $driver instanceof PushinPayDriver) {
            return response()->json(['received' => true], 503);
        }

        $apiStatus = $driver->refreshTransactionStatus($transactionId, $credentials);
        if ($apiStatus === null) {
            return response()->json(['received' => true], 503);
        }
        if ($apiStatus === 'pending') {
            return response()->json(['received' => true]);
        }

        if ($order === null && $apiStatus === 'paid') {
            $order = app(PushinPayRecurringChargeService::class)->findOrCreatePaidRenewal($transactionId, $request->all());
        }
        if ($order === null) {
            return response()->json(['received' => true]);
        }

        if ($apiStatus === 'paid') {
            PaymentWebhookDispatcher::dispatch('pushinpay', $transactionId, 'order.paid', 'paid', $request->all());
        } elseif ($apiStatus === 'cancelled' && in_array($order->status, ['completed', 'disputed', 'refund_pending'], true)) {
            PaymentWebhookDispatcher::dispatch('pushinpay', $transactionId, 'order.refunded', 'refunded', $request->all());
        } elseif ($apiStatus === 'cancelled') {
            PaymentWebhookDispatcher::dispatch('pushinpay', $transactionId, 'order.cancelled', 'cancelled', $request->all());
        }

        return response()->json(['received' => true]);
    }

    /**
     * Saque: o status que marca pago/falha é o da API, não o corpo do aviso.
     */
    private function handleCashOut(Request $request, Withdrawal $withdrawal, string $transactionId): JsonResponse
    {
        if (! GatewayInboundWebhookAuth::verifyPushinPay($request, (int) $withdrawal->tenant_id)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $status = strtolower(trim((string) $request->input('status', '')));
        $claimed = $status === 'paid'
            ? 'paid'
            : (in_array($status, ['canceled', 'cancelled'], true) ? 'failed' : '');

        $dedupKey = 'cashout:'.$transactionId.':'.$status.':'.$withdrawal->id;
        $scope = GatewayWebhookEventDedup::defaultScope((int) $withdrawal->tenant_id, 'pushinpay:tenant:'.$withdrawal->tenant_id);
        if (! GatewayWebhookEventDedup::begin('pushinpay', $dedupKey, $scope)) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        if ($claimed === '') {
            GatewayWebhookEventDedup::release('pushinpay', $dedupKey, $scope);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        $rawValue = $request->input('value');
        $amountBrl = is_numeric($rawValue) ? round(((float) $rawValue) / 100, 2) : null;

        try {
            $result = PayoutWebhookGuard::applyConfirmedStatus(
                $withdrawal->fresh(),
                'pushinpay',
                $claimed,
                $claimed === 'failed'
                    ? 'Payout Pushin Pay falhou (webhook canceled).'
                    : 'Payout Pushin Pay confirmado.',
                [
                    'amount' => $amountBrl,
                    'currency' => 'BRL',
                ]
            );
            if (! empty($result['applied']) || ($result['result'] ?? null) === 'rejected') {
                GatewayWebhookEventDedup::complete('pushinpay', $dedupKey, scope: $scope);
            } else {
                GatewayWebhookEventDedup::release('pushinpay', $dedupKey, $scope);
            }
        } catch (\Throwable $e) {
            GatewayWebhookEventDedup::release('pushinpay', $dedupKey, $scope, $e->getMessage());
            throw $e;
        }

        return response()->json([
            'received' => true,
            'applied' => $result['applied'],
            'result' => $result['result'],
        ]);
    }

    /**
     * med_created abre a disputa e retém o saldo. Outros med_* ficam registrados
     * sem alterar a carteira até a PushinPay documentar o desfecho.
     */
    private function handleMed(Request $request, string $event): JsonResponse
    {
        if ($event !== 'med_created') {
            Log::info('PushinPayWebhook: evento MED sem tratamento de carteira', ['event' => $event]);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        $transactionId = trim((string) $request->input('transaction_id', ''));
        $infractionId = trim((string) $request->input('infraction_id', ''));
        if ($transactionId === '' || $infractionId === '') {
            return response()->json(['message' => 'transaction_id and infraction_id required'], 400);
        }

        $order = app(PushinPayMedService::class)->findOrder($transactionId, trim((string) $request->input('end_to_end_id', '')));
        if ($order === null) {
            Log::warning('PushinPayWebhook: pedido não encontrado para MED', [
                'transaction_id' => $transactionId,
                'infraction_id' => $infractionId,
            ]);

            return response()->json(['message' => 'Order not found'], 404);
        }

        if (! GatewayInboundWebhookAuth::verifyPushinPay($request, (int) $order->tenant_id)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $eventId = 'med_created:'.$infractionId;
        $scope = GatewayWebhookEventDedup::defaultScope((int) $order->tenant_id, 'pushinpay:tenant:'.$order->tenant_id);
        if (! GatewayWebhookEventDedup::begin('pushinpay', $eventId, $scope)) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        try {
            app(PushinPayMedService::class)->syncOpened($order, $request->all());
            GatewayWebhookEventDedup::complete('pushinpay', $eventId, scope: $scope);
        } catch (\Throwable $e) {
            GatewayWebhookEventDedup::release('pushinpay', $eventId, $scope, $e->getMessage());
            Log::warning('PushinPayWebhook: falha ao processar MED', [
                'order_id' => $order->id,
                'infraction_id' => $infractionId,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return response()->json(['message' => 'MED processing failed'], 500);
        }

        return response()->json(['received' => true]);
    }
}
