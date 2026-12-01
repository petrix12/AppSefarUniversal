<?php
namespace App\Mail;
use App\Models\CrmQuoteDelivery;
use App\Services\{CrmQuotePdf, CrmQuoteTemplates};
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
        return $this->subject($subject)->view('mail.crm-quote', compact('snapshot','url','payUrl'))
            ->withSymfonyMessage(fn ($message) => $message->getHeaders()->addTextHeader('X-Sefar-Quote-Delivery', (string) $this->delivery->id))
            ->attachData(app(CrmQuotePdf::class)->render($snapshot, $payUrl), $snapshot['number'].'.pdf', ['mime' => 'application/pdf']);
    }
}
