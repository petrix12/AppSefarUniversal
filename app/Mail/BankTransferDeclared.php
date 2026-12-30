<?php

namespace App\Mail;

use App\Models\QuickPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class BankTransferDeclared extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(public QuickPayment $payment) {}

    public function build(): static
    {
        return $this->subject('Transferencia declarada · Pendiente de verificar · '.$this->payment->uuid)
            ->view('emails.bank-transfer-declared');
    }
}
