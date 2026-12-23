<?php

namespace App\Services;

use App\Gateways\GatewayRegistry;
use App\Gateways\PushinPay\PushinPayDriver;
use App\Jobs\ProcessPaymentWebhook;
use App\Models\Order;
use App\Services\CajuPay\CajuPayCheckoutCompletionService;
use App\Services\LinaOpenx\LinaOpenxCheckoutService;
use App\Services\MercadoPago\MercadoPagoCheckoutCompletionService;
use App\Support\GatewayPaymentCredentials;
use Illuminate\Support\Facades\Log;

class PendingOrderGatewaySync
{
    /**
     * Consulta a adquirente e aprova o pedido se a API já reportar pago.
     *
     * @param  array<string, mixed>  $sessionStored
     */
    public function tryComplete(
        Order $order,
        bool $freshLookup = false,
        array $sessionStored = [],
        string $source = 'order_status_poll',
    ): void {
        if ($order->status !== 'pending') {
            return;
        }

        $gatewaySlug = (string) ($order->gateway ?: '');
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $cajupaySessionToken = is_string($meta['cajupay_session_token'] ?? null) ? trim($meta['cajupay_session_token']) : '';
        if ($cajupaySessionToken === '' && is_string($meta['cajupay_sdk_token'] ?? null)) {
            $cajupaySessionToken = trim($meta['cajupay_sdk_token']);
        }
        if ($cajupaySessionToken === '' && is_string($sessionStored['session_token'] ?? null)) {
            $cajupaySessionToken = trim($sessionStored['session_token']);
        }
        $isCajuPayCheckout = $gatewaySlug === 'cajupay'
            || ($cajupaySessionToken !== '' && in_array($order->payment_method, ['card', 'apple_pay', 'google_pay'], true));

        if ($isCajuPayCheckout && $cajupaySessionToken !== '') {
            try {
                app(CajuPayCheckoutCompletionService::class)->tryCompleteFromPublicSession($order);
                $order->refresh();
            } catch (\Throwable $e) {
                Log::debug('PendingOrderGatewaySync: falha poll CajuPay SDK', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }

        if ($gatewaySlug === 'linaopenx' || $order->payment_method === 'open_finance') {
            try {
                app(LinaOpenxCheckoutService::class)->tryCompleteFromApi($order);
                $order->refresh();
            } catch (\Throwable $e) {
                Log::debug('PendingOrderGatewaySync: falha poll Lina OpenX', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }

        if ($gatewaySlug === 'mercadopago') {
            try {
                app(MercadoPagoCheckoutCompletionService::class)->tryCompleteFromPaymentApi($order);
                $order->refresh();
            } catch (\Throwable $e) {
                Log::debug('PendingOrderGatewaySync: falha poll Mercado Pago', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }

        if ($gatewaySlug === '' || empty($order->gateway_id)) {
            return;
        }

        try {
            $credentials = GatewayPaymentCredentials::resolve($order->tenant_id, $gatewaySlug, $order);
            if ($credentials === null) {
                return;
            }

            $driver = GatewayRegistry::driver($gatewaySlug);
            $efiNeedsCert = $gatewaySlug === 'efi' && empty($credentials['certificate_path'] ?? '');
            if (! $driver || $efiNeedsCert) {
                return;
            }

            $statusLookupId = (string) $order->gateway_id;
            if ($gatewaySlug === 'cajupay' && $cajupaySessionToken !== '') {
                $statusLookupId = $cajupaySessionToken;
            }

            $apiStatus = $this->lookupStatus($driver, $gatewaySlug, $statusLookupId, $credentials, $freshLookup);
            if ($apiStatus === 'paid') {
                $dispatchId = (string) ($order->gateway_id ?: $statusLookupId);
                ProcessPaymentWebhook::dispatchSync(
                    $gatewaySlug,
                    $dispatchId,
                    $gatewaySlug === 'cajupay' ? 'checkout.payment.paid' : 'order.paid',
                    'paid',
                    [
                        'source' => $source,
                        'webhook_source' => $gatewaySlug === 'cajupay' ? $source : '',
                    ]
                );
                $order->refresh();
            }
        } catch (\Throwable $e) {
            Log::debug('PendingOrderGatewaySync: falha ao consultar status no gateway', [
                'order_id' => $order->id,
                'gateway' => $gatewaySlug,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function lookupStatus(
        object $driver,
        string $gatewaySlug,
        string $transactionId,
        array $credentials,
        bool $freshLookup,
    ): ?string {
        if ($freshLookup && $gatewaySlug === 'pushinpay' && $driver instanceof PushinPayDriver) {
            $fresh = $driver->refreshTransactionStatus($transactionId, $credentials);
            if (is_string($fresh) && $fresh !== '') {
                return $fresh;
            }
        }

        return $driver->getTransactionStatus($transactionId, $credentials);
    }
}
