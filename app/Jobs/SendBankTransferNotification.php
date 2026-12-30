<?php

namespace App\Jobs;

use App\Services\QuickPaymentBankTransfer;
use Illuminate\Foundation\Bus\Dispatchable;

class SendBankTransferNotification
{
    use Dispatchable;

    public function __construct(public int $paymentId) {}

    public function handle(QuickPaymentBankTransfer $transfers): void
    {
        $transfers->notify($this->paymentId);
    }
}
