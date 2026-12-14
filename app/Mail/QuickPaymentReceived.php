<?php
namespace App\Mail;
use App\Models\QuickPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
class QuickPaymentReceived extends Mailable
{
    use Queueable,SerializesModels;
    public function __construct(public QuickPayment $payment) {}
    public function build()
    {
        return $this->subject(($this->payment->stripe_mode==='live'?'':'[PRUEBA] ').'Pago rápido confirmado · '.$this->payment->uuid)->view('emails.quick-payment-received');
    }
}
