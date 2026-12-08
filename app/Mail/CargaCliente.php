<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class CargaCliente extends Mailable
{
    use Queueable, SerializesModels;

    public $user;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(User $user)
    {
        $this->user = $user;
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        // This confirmation has no validated missing-field report. Supply the
        // optional view input explicitly and render from the recipient passed
        // to the mailable, even when no authenticated web session is available.
        return $this->view('mail.carga-cliente', ['no_cargadas' => ''])
            ->subject('GRACIAS ' . strtoupper($this->user->name) . ' POR ACTUALIZAR SU ÁRBOL GENEALÓGICO');
    }
}
