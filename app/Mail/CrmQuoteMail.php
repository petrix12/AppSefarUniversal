<?php
namespace App\Mail;
use App\Models\CrmQuoteDelivery;
use App\Services\{CrmQuoteEmail, CrmQuotePdf, CrmQuoteTemplates};
use Illuminate\Mail\Mailable;
class CrmQuoteMail extends Mailable
{
    public function __construct(public CrmQuoteDelivery $delivery) {}
    public function build(): self
    {
        $snapshot = $this->delivery->snapshot;
        $url = route('quotes.public.show', $this->delivery->token);
        $payUrl = route('quotes.public.pay', $this->delivery->token);
        $templates = app(CrmQuoteTemplates::class);
        $subject = $this->delivery->kind === 'followup' ? '¿Desea continuar con su presupuesto '.$snapshot['number'].'?'
            : $templates->personalize($snapshot['content']['email_subject'], $snapshot);
        $trackingUrl = route('quotes.public.open', $this->delivery->token);
        $data = app(CrmQuoteEmail::class)->data($snapshot, $this->delivery->kind === 'followup') + compact('url','payUrl','trackingUrl');
        return $this->subject($subject)->view('mail.crm-quote', $data)->text('mail.crm-quote-text', $data)
            ->withSymfonyMessage(fn ($message) => $message->getHeaders()->addTextHeader('X-Sefar-Quote-Delivery', (string) $this->delivery->id))
            ->attachData(app(CrmQuotePdf::class)->render($snapshot, $payUrl), $snapshot['number'].'.pdf', ['mime' => 'application/pdf']);
    }
}
