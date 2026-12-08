<?php
namespace App\Mail;
use App\Models\CommunicationMessage;
use Illuminate\Mail\Mailable;
class CommunicationMail extends Mailable
{
    public function __construct(public CommunicationMessage $communication) {}
    public function build(): self
    {
        $row=$this->communication;
        return $this->subject($row->subject ?: 'Sefar Universal')->view('mail.communication',['communication'=>$row])
            ->text('mail.communication-text',['communication'=>$row])->replyTo(config('communications.reply_to'))
            ->withSymfonyMessage(function ($email) use ($row) {
                $email->getHeaders()->addTextHeader('X-Sefar-Communication',(string)$row->id);
                if ($row->kind!=='manual') $email->getHeaders()->addTextHeader('Auto-Submitted','auto-generated');
                $reference=data_get($row->headers,'in_reply_to');
                if (is_string($reference) && preg_match('/^[^\s<>@]+@[^\s<>@]+$/D',$reference)) {
                    $email->getHeaders()->addIdHeader('In-Reply-To',$reference);
                    $email->getHeaders()->addIdHeader('References',[$reference]);
                }
            });
    }
}
