<?php

namespace App\Jobs;

use App\Services\QuickPaymentCheckout;
use Illuminate\Foundation\Bus\Dispatchable;

class SendQuickPaymentNotification
{
    use Dispatchable;

    public function __construct(public int $paymentId) {}

    public function handle(QuickPaymentCheckout $checkout): void
    {
        $checkout->notify($this->paymentId);
    }
}
