@component('mail.layouts.base', ['title' => 'Confirma tu correo', 'preheader' => 'Confirma tu correo para continuar tu registro en Sefar Universal.'])
<h1>Confirma tu correo</h1>
<p>Estás a un paso de completar tu registro en <strong>Sefar Universal</strong>.</p>
<p>Pulsa el botón para confirmar tu dirección y vuelve al formulario para continuar.</p>
@include('mail.partials.action', ['url' => $confirmationUrl, 'label' => 'Confirmar mi correo'])
<p>Este enlace es válido durante {{ $minutes }} minutos. Si no solicitaste este registro, puedes ignorar el mensaje.</p>
@endcomponent
