<?php

namespace App\Jobs;

use App\Models\ApiApplication;
use App\Models\Order;
use App\Services\OrderFeeBreakdownService;
use App\Support\Rls\AppliesRlsJobCleanup;
use App\Support\Rls\RunsUnderRls;
use App\Support\SafeOutboundHttp;
use App\Support\WebhookCustomerPayload;
use InvalidArgumentException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendApiApplicationWebhookJob implements ShouldQueue
{
    use AppliesRlsJobCleanup;
    use Dispatchable, InteractsWithQueue, Queueable, RunsUnderRls, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public int $orderId,
        public string $eventName
    ) {
        $this->onQueue((string) config('queue.webhooks_queue', 'webhooks'));
    }

    public function handle(): void
    {
        $this->runUnderOrderRls($this->orderId, function () {
            $this->handleWithinOrderContext();
        });
    }

    private function handleWithinOrderContext(): void
    {
        $order = Order::with('apiApplication')->find($this->orderId);
        if (! $order || ! $order->api_application_id) {
            return;
        }

        $app = $order->apiApplication;
        if (! $app || ! $app->webhook_url || ! $app->is_active) {
            return;
        }

        $payload = [
            'event' => $this->eventName,
            'order_id' => $order->id,
            'amount' => (float) $order->amount,
            'amount_net' => OrderFeeBreakdownService::forOrder($order)['net'],
            'status' => $order->status,
            'email' => $order->email,
            'metadata' => $order->metadata ?? [],
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];

        $customer = WebhookCustomerPayload::fromOrder($order);
        if ($customer !== []) {
            $payload['customer'] = $customer;
        }

        $body = json_encode($payload);
        $headers = ['Content-Type' => 'application/json'];

        if ($app->webhook_secret !== null && $app->webhook_secret !== '') {
            $headers['X-Webhook-Signature'] = hash_hmac('sha256', $body, $app->webhook_secret);
        }

        try {
            $response = SafeOutboundHttp::post(
                (string) $app->webhook_url,
                (string) $body,
                $headers,
            );

            if (! $response->successful()) {
                Log::warning('ApiApplication webhook non-2xx', [
                    'api_application_id' => $app->id,
                    'order_id' => $order->id,
                    'status' => $response->status(),
                ]);
            }
        } catch (InvalidArgumentException $e) {
            Log::warning('ApiApplication webhook URL blocked', [
                'api_application_id' => $app->id,
                'order_id' => $order->id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('ApiApplication webhook failed', [
                'api_application_id' => $app->id,
                'order_id' => $order->id,
            ]);
            throw $e;
        }
    }
}
