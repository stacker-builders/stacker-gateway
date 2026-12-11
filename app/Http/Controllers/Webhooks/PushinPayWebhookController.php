<?php

namespace App\Http\Controllers\Webhooks;

use App\Gateways\GatewayRegistry;
use App\Gateways\PushinPay\PushinPayDriver;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Subscription;
use App\Services\PushinPay\PushinPayRecurringChargeService;
use App\Support\GatewayInboundWebhookAuth;
use App\Support\GatewayPaymentCredentials;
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
        $transactionId = trim((string) $request->input('id', ''));
        if ($transactionId === '') {
            return response()->json(['received' => true]);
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
}
