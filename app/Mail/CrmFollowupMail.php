<?php
namespace App\Mail;
use Illuminate\Mail\Mailable;
class CrmFollowupMail extends Mailable
{
    public function __construct(public int $recipientId,public array $context,public string $followupUrl,public ?string $communicationBody=null){}
    public function build(): self
    {
        return $this->subject(preg_replace('/[\r\n]+/',' ',$this->context['title']))->view('mail.crm-followup')->text('mail.crm-followup-text')
            ->withSymfonyMessage(function ($message) {
                $message->getHeaders()->addTextHeader('X-Sefar-Followup-Recipient',(string)$this->recipientId);
                $message->getHeaders()->addTextHeader('Auto-Submitted','auto-generated');
            });
    }
}
