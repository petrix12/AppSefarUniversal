<?php

namespace App\Mail;

use App\Models\CrmQuotePaymentOrder;
use App\Services\CrmQuotePdf;
use Illuminate\Mail\Mailable;

class CrmQuoteReceiptMail extends Mailable
{
    public function __construct(public CrmQuotePaymentOrder $order) {}

    public function build(): self
    {
        return $this->subject('Comprobante de pago · '.$this->order->quote->quote_number)
            ->view('mail.crm-quote-receipt')
            ->attachData(app(CrmQuotePdf::class)->receipt($this->order), 'Comprobante-'.$this->order->quote->quote_number.'.pdf', ['mime'=>'application/pdf']);
    }
}
