<?php

namespace App\Listeners;

use App\Events\OrderPending;
use App\Services\AffiliateCommissionRecorder;

class RecordAffiliateCommissionOnOrderPending
{
    public function handle(OrderPending $event): void
    {
        try {
            if ($event->order->status !== 'pending') {
                return;
            }

            AffiliateCommissionRecorder::recordForOrder($event->order);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
