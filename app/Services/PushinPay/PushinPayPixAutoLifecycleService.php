<?php

namespace App\Services\PushinPay;

use App\Models\Order;
use App\Models\Subscription;
use App\Services\PushinPayPixRecorrenteService;
use App\Support\GatewayPaymentCredentials;
use Illuminate\Support\Facades\Log;

class PushinPayPixAutoLifecycleService
{
    public function cancelRemote(Subscription $subscription): void
    {
        if (! $this->isPushinPaySubscription($subscription)) {
            return;
        }

        $subscriptionId = trim((string) $subscription->gateway_subscription_id);
        if ($subscriptionId === '') {
            return;
        }

        $credentials = GatewayPaymentCredentials::resolve($subscription->tenant_id, 'pushinpay');
        if ($credentials === null) {
            Log::info('PushinPayPixAutoLifecycleService: sem credencial para cancelar assinatura', [
                'subscription_id' => $subscription->id,
            ]);

            return;
        }

        try {
            (new PushinPayPixRecorrenteService($credentials))->cancelSubscription($subscriptionId);
        } catch (\Throwable $e) {
            Log::warning('PushinPayPixAutoLifecycleService: falha ao cancelar assinatura', [
                'subscription_id' => $subscription->id,
                'pushinpay_subscription_id' => $subscriptionId,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
        }
    }

    private function isPushinPaySubscription(Subscription $subscription): bool
    {
        $gateway = Order::query()
            ->where('user_id', $subscription->user_id)
            ->where('product_id', $subscription->product_id)
            ->where('payment_method', 'pix_auto')
            ->where('gateway', 'pushinpay')
            ->orderByDesc('id')
            ->value('gateway');

        return $gateway === 'pushinpay';
    }
}
