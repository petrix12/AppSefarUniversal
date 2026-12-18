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
        if (!str_contains($subject,$snapshot['number'])) $subject.=' ['.$snapshot['number'].']';
        $trackingUrl = route('quotes.public.open', $this->delivery->token);
        $unsubscribeUrl = route('quotes.public.unsubscribe.show',$this->delivery->token);
        $captures=app(\App\Services\EmailCaptureBlocks::class);
        $recipient=$captures->hasReferences(($snapshot['content']['email_body'] ?? '').' '.$this->delivery->message_body)
            ? app(\App\Services\CrmCaptureLinks::class)->forEmail($snapshot['recipient_email'] ?? '', ['name'=>$snapshot['recipient']], $this->delivery->quote?->client, $this->delivery->quote?->lead) : null;
        $data = app(CrmQuoteEmail::class)->data($snapshot, $this->delivery->kind === 'followup', $recipient) + compact('url','payUrl','trackingUrl','unsubscribeUrl');
        if ($this->delivery->kind==='followup') {
            $body=$this->delivery->message_body ?: 'Respetado/a {{nombre}}, ¿desea avanzar con su presupuesto de {{servicio}} o necesita aclarar alguna duda? Nuestro equipo está a su disposición.';
            $data['blocks']=app(CrmQuoteEmail::class)->blocks($body,$snapshot,$recipient);
            return $this->subject($subject)->view('mail.crm-quote-followup',$data)->text('mail.crm-quote-followup-text', $data+['followupBody'=>$templates->personalize($body,$snapshot)])
                ->replyTo(config('communications.reply_to','app@sefaruniversal.eu'))
                ->withSymfonyMessage(function ($message) { $message->getHeaders()->addTextHeader('X-Sefar-Quote-Delivery',(string)$this->delivery->id); $message->getHeaders()->addTextHeader('Auto-Submitted','auto-generated'); });
        }
        return $this->subject($subject)->view('mail.crm-quote', $data)->text('mail.crm-quote-text', $data)
            ->replyTo(config('communications.reply_to','app@sefaruniversal.eu'))
            ->withSymfonyMessage(fn ($message) => $message->getHeaders()->addTextHeader('X-Sefar-Quote-Delivery', (string) $this->delivery->id))
            ->attachData(app(CrmQuotePdf::class)->render($snapshot, $payUrl), $snapshot['number'].'.pdf', ['mime' => 'application/pdf']);
    }
}
