<?php

namespace App\Listeners;

use App\Events\SubscriptionCancelled;
use App\Services\PushinPay\PushinPayPixAutoLifecycleService;

class CancelPushinPayPixAutoOnSubscriptionCancelled
{
    public function handle(SubscriptionCancelled $event): void
    {
        app(PushinPayPixAutoLifecycleService::class)->cancelRemote($event->subscription);
    }
}
