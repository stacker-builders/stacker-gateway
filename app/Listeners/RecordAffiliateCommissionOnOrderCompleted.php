<?php

namespace App\Listeners;

use App\Events\OrderCompleted;
use App\Models\PanelNotification;
use App\Services\AffiliateCommissionNotifier;
use App\Services\AffiliateCommissionRecorder;

class RecordAffiliateCommissionOnOrderCompleted
{
    public function __construct(
        protected AffiliateCommissionNotifier $notifier,
    ) {}

    public function handle(OrderCompleted $event): void
    {
        try {
            $commission = AffiliateCommissionRecorder::recordForOrder($event->order);
            if ($commission === null) {
                return;
            }

            $alreadyNotified = PanelNotification::query()
                ->where('user_id', $commission->affiliate_user_id)
                ->where('event_key', 'affiliate_sale_'.$commission->order_id)
                ->exists();

            if (! $alreadyNotified) {
                $this->notifier->notifyNewCommission($commission);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
