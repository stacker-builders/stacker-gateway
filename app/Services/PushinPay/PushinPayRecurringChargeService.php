<?php

namespace App\Services\PushinPay;

use App\Models\Order;
use App\Models\Subscription;

/**
 * Parcela seguinte do PIX recorrente chega com um id novo e o subscription_id.
 */
class PushinPayRecurringChargeService
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function findOrCreatePaidRenewal(string $transactionId, array $payload): ?Order
    {
        $existing = Order::query()
            ->where('gateway', 'pushinpay')
            ->where('gateway_id', $transactionId)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $subscriptionId = trim((string) ($payload['subscription_id'] ?? ''));
        if ($subscriptionId === '') {
            return null;
        }

        $subscription = Subscription::query()
            ->where('gateway_subscription_id', $subscriptionId)
            ->first();
        if ($subscription === null) {
            return null;
        }

        $original = Order::query()
            ->where('gateway', 'pushinpay')
            ->where('metadata->pushinpay_subscription_id', $subscriptionId)
            ->orderBy('id')
            ->first();
        if ($original === null) {
            return null;
        }

        $installment = (int) ($payload['installment_number'] ?? 0);
        $laterCharge = $installment >= 2
            || ($original->status === 'completed' && (string) $original->gateway_id !== $transactionId);
        if (! $laterCharge) {
            return null;
        }

        $plan = $subscription->subscriptionPlan;
        $cents = $payload['value'] ?? null;
        $amount = is_numeric($cents)
            ? round(((float) $cents) / 100, 2)
            : (float) ($plan?->price ?? $original->amount);

        return Order::query()->create([
            'tenant_id' => $subscription->tenant_id,
            'user_id' => $subscription->user_id,
            'product_id' => $subscription->product_id,
            'product_offer_id' => $original->product_offer_id,
            'subscription_plan_id' => $subscription->subscription_plan_id,
            'is_renewal' => true,
            'amount' => $amount,
            'email' => $original->email,
            'cpf' => $original->cpf,
            'phone' => $original->phone,
            'status' => 'pending',
            'gateway' => 'pushinpay',
            'gateway_id' => $transactionId,
            'payment_method' => 'pix_auto',
            'metadata' => [
                'checkout_payment_method' => 'pix_auto',
                'pushinpay_subscription_id' => $subscriptionId,
                'pushinpay_installment_number' => $installment > 0 ? $installment : null,
                'subscription_id' => $subscription->id,
                'subscription_auto_renewal' => true,
            ],
        ]);
    }
}
