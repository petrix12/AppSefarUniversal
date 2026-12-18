<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class CrmCaptureOwnerMail extends Mailable
{
    public function __construct(
        public int $notificationId,
        public string $ownerName,
        public string $representedName,
        public string $formName,
        public string $submittedAt,
        public string $responseUrl,
    ) {}

    public function build(): self
    {
        return $this->subject('Nuevo formulario recibido de '.preg_replace('/[\r\n]+/', ' ', $this->representedName))
            ->view('mail.crm-capture-owner')->text('mail.crm-capture-owner-text')
            ->withSymfonyMessage(function ($message) {
                $message->getHeaders()->addTextHeader('X-Sefar-Capture-Owner-Notification', (string) $this->notificationId);
                $message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
            });
    }
}
