<?php

namespace App\Listeners;

use App\Events\OrderCancelled;
use App\Events\OrderRejected;
use App\Services\CouponCheckoutService;

/**
 * Libera reserva de cupom quando o pedido não será pago.
 */
class ReleaseCouponReservationOnOrderTerminal
{
    public function __construct(
        protected CouponCheckoutService $couponCheckout
    ) {}

    public function handleCancelled(OrderCancelled $event): void
    {
        $this->couponCheckout->releaseReservationFromOrder($event->order);
    }

    public function handleRejected(OrderRejected $event): void
    {
        $this->couponCheckout->releaseReservationFromOrder($event->order);
    }
}
