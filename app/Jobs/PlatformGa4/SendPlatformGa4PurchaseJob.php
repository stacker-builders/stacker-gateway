<?php

namespace App\Jobs\PlatformGa4;

use App\Models\Order;
use App\Services\PlatformGa4\PlatformGa4MeasurementClient;
use App\Support\Rls\AppliesRlsJobCleanup;
use App\Support\Rls\RunsUnderRls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendPlatformGa4PurchaseJob implements ShouldQueue
{
    use AppliesRlsJobCleanup;
    use Dispatchable, InteractsWithQueue, Queueable, RunsUnderRls, SerializesModels;

    public int $tries = 3;

    public int $timeout = 20;

    public function __construct(public int $orderId) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(PlatformGa4MeasurementClient $client): void
    {
        $this->runUnderOrderRls($this->orderId, function () use ($client) {
            $order = Order::query()->find($this->orderId);
            if ($order === null) {
                return;
            }

            $client->sendPurchase($order);
        });
    }
}
