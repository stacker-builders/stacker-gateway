<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\UtmifyIntegration;
use App\Models\UtmifyOrderDispatch;
use App\Services\SellerIntegrationVisibility;
use App\Services\UtmifyService;
use App\Support\Rls\AppliesRlsJobCleanup;
use App\Support\Rls\RunsUnderRls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class UtmifySendOrderJob implements ShouldQueue
{
    use AppliesRlsJobCleanup;
    use Dispatchable, InteractsWithQueue, Queueable, RunsUnderRls, SerializesModels;

    public int $tries;

    public int $timeout;

    public function __construct(
        public int $utmifyIntegrationId,
        public int $orderId,
        public string $utmifyStatus,
        public ?string $approvedAt = null,
        public ?string $refundedAt = null
    ) {
        $this->tries = (int) config('utmify.retry.tries', 10);
        $this->timeout = (int) config('utmify.retry.timeout', 60);
        $this->onQueue((string) config('utmify.queue', 'utmify-tracking'));
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        $backoff = config('utmify.retry.backoff', [30, 60, 120, 300, 600, 1200, 1800, 3600]);

        return is_array($backoff) ? array_map('intval', $backoff) : [30, 60, 120];
    }

    public function handle(UtmifyService $utmifyService): void
    {
        $this->runUnderOrderRls($this->orderId, function () use ($utmifyService) {
            $this->handleWithinOrderContext($utmifyService);
        });
    }

    private function handleWithinOrderContext(UtmifyService $utmifyService): void
    {
        $integration = UtmifyIntegration::with('products:id')
            ->find($this->utmifyIntegrationId);

        if (! $integration || ! $integration->is_active || ! $integration->api_key) {
            return;
        }

        $tenantId = $integration->tenant_id !== null ? (int) $integration->tenant_id : null;
        if (! SellerIntegrationVisibility::effectiveForTenant(SellerIntegrationVisibility::UTMIFY, $tenantId)) {
            Log::warning('UtmifySendOrderJob skipped (integration visibility disabled)', [
                'order_id' => $this->orderId,
                'utmify_integration_id' => $this->utmifyIntegrationId,
                'tenant_id' => $tenantId,
                'status' => $this->utmifyStatus,
            ]);

            return;
        }

        $order = Order::with(['user', 'product', 'orderItems.product', 'orderItems.productOffer', 'orderItems.subscriptionPlan'])
            ->find($this->orderId);

        if (! $order) {
            return;
        }

        if ($this->shouldSkipSend($order)) {
            Log::warning('UtmifySendOrderJob skipped', [
                'order_id' => $this->orderId,
                'utmify_integration_id' => $this->utmifyIntegrationId,
                'status' => $this->utmifyStatus,
                'order_status' => $order->status,
            ]);

            return;
        }

        $dispatch = UtmifyOrderDispatch::query()->firstOrCreate(
            [
                'order_id' => $this->orderId,
                'utmify_integration_id' => $this->utmifyIntegrationId,
                'utmify_status' => $this->utmifyStatus,
            ],
            [
                'tenant_id' => $order->tenant_id,
                'dispatch_status' => UtmifyOrderDispatch::DISPATCH_PENDING,
                'attempts' => 0,
            ]
        );

        if ($dispatch->dispatch_status === UtmifyOrderDispatch::DISPATCH_SENT) {
            return;
        }

        $dispatch->increment('attempts');

        try {
            $utmifyService->sendOrder($order, $this->utmifyStatus, $integration->api_key, [
                'approved_at' => $this->approvedAt,
                'refunded_at' => $this->refundedAt,
            ]);

            $dispatch->update([
                'dispatch_status' => UtmifyOrderDispatch::DISPATCH_SENT,
                'sent_at' => now(),
                'last_error' => null,
            ]);

            $this->markOrderSentMetadata($order);

            Log::info('UtmifySendOrderJob sent', [
                'order_id' => $this->orderId,
                'utmify_integration_id' => $this->utmifyIntegrationId,
                'status' => $this->utmifyStatus,
            ]);
        } catch (\Throwable $e) {
            $dispatch->update([
                'dispatch_status' => UtmifyOrderDispatch::DISPATCH_PENDING,
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ]);

            Log::warning('UtmifySendOrderJob failed', [
                'order_id' => $this->orderId,
                'utmify_integration_id' => $this->utmifyIntegrationId,
                'status' => $this->utmifyStatus,
                'attempt' => $this->attempts(),
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $order = Order::query()->find($this->orderId);
        if (! $order) {
            return;
        }

        if ($this->dispatchAlreadySent()) {
            return;
        }

        UtmifyOrderDispatch::query()
            ->where('order_id', $this->orderId)
            ->where('utmify_integration_id', $this->utmifyIntegrationId)
            ->where('utmify_status', $this->utmifyStatus)
            ->update([
                'dispatch_status' => UtmifyOrderDispatch::DISPATCH_FAILED,
                'last_error' => $exception !== null
                    ? mb_substr($exception->getMessage(), 0, 500)
                    : null,
            ]);

        $meta = is_array($order->metadata) ? $order->metadata : [];
        $meta['utmify_failed_at'] = now()->toIso8601String();
        if ($exception !== null) {
            $meta['utmify_last_error'] = mb_substr($exception->getMessage(), 0, 500);
        }
        $order->update(['metadata' => $meta]);

        Log::error('UtmifySendOrderJob failed after retries', [
            'order_id' => $this->orderId,
            'utmify_integration_id' => $this->utmifyIntegrationId,
            'status' => $this->utmifyStatus,
            'message' => $exception?->getMessage(),
        ]);
    }

    private function markOrderSentMetadata(Order $order): void
    {
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $now = now()->toIso8601String();

        $externalOrderId = app(UtmifyService::class)->resolveExternalOrderId($order);
        if ($externalOrderId !== '') {
            $meta['utmify_order_id'] = $externalOrderId;
        }

        if ($this->utmifyStatus === 'paid') {
            $meta['utmify_paid_sent_at'] = $now;
            if (is_string($this->approvedAt) && trim($this->approvedAt) !== '') {
                $meta['utmify_approved_at'] = trim($this->approvedAt);
            }
            unset($meta['utmify_last_error'], $meta['utmify_failed_at']);
        } elseif ($this->utmifyStatus === 'waiting_payment') {
            $meta['utmify_waiting_sent_at'] = $now;
        }

        $order->update(['metadata' => $meta]);
    }

    private function shouldSkipSend(Order $order): bool
    {
        if ($this->dispatchAlreadySent()) {
            return true;
        }

        if ($this->utmifyStatus === 'waiting_payment') {
            if ($order->status === 'completed' || $this->dispatchAlreadySentForStatus('paid')) {
                return true;
            }
        }

        if (in_array($this->utmifyStatus, ['refused', 'refunded', 'chargedback'], true) && $order->status === 'pending') {
            return true;
        }

        return false;
    }

    private function dispatchAlreadySent(): bool
    {
        return $this->dispatchAlreadySentForStatus($this->utmifyStatus);
    }

    private function dispatchAlreadySentForStatus(string $utmifyStatus): bool
    {
        return UtmifyOrderDispatch::query()
            ->where('order_id', $this->orderId)
            ->where('utmify_integration_id', $this->utmifyIntegrationId)
            ->where('utmify_status', $utmifyStatus)
            ->where('dispatch_status', UtmifyOrderDispatch::DISPATCH_SENT)
            ->exists();
    }
}
