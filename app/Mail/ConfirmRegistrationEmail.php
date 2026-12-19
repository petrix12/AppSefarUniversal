<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class ConfirmRegistrationEmail extends Mailable
{
    public function __construct(public string $confirmationUrl, public int $minutes) {}
    public function build()
    {
        return $this->subject('Confirma tu registro en Sefar Universal')
            ->view('mail.confirm-registration')->text('mail.confirm-registration-text');
    }
}
