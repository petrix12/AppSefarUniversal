<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Support\HtmlString;

class CosStatusChangedMail extends Mailable
{
    public function __construct(public int $notificationId, public array $content) {}

    public function build(): self
    {
        return $this->subject($this->content['subject'])
            ->view('mail.cos-status-message', ['htmlBody' => new HtmlString($this->content['html'])])
            ->text('mail.cos-status-message-text', ['textBody' => $this->content['text']])
            ->withSymfonyMessage(function ($message): void {
                $message->getHeaders()->addTextHeader('X-Sefar-COS-Notification', (string) $this->notificationId);
            });
    }
}
