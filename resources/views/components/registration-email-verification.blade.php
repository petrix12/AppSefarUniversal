@props(['autoSubmit' => false])
@if(app(\App\Services\RegistrationSecurity::class)->policy()['email_verification_required'])
<x-registration-email-assets />
<section class="registration-email-check" data-registration-email @if($autoSubmit) data-auto-submit="true" @endif data-send-url="{{ route('registration-email.send') }}" data-status-url="{{ route('registration-email.status') }}">
    <strong>Confirma tu correo si es tu primer registro</strong>
    <p>{{ $autoSubmit ? 'Completa tus datos y confirma el enlace que recibirás por correo. Conserva esta pestaña abierta: continuarás automáticamente al pago.' : 'Te enviaremos un enlace para confirmar tu dirección. Conserva esta pestaña abierta para continuar.' }}</p>
    <x-turnstile action="registration_email" :response-field="false" appearance="interaction-only" />
    <button type="{{ $autoSubmit ? 'submit' : 'button' }}" class="btn btn-primary cfrSefar" data-email-send>{{ $autoSubmit ? 'Enviar enlace de verificación de correo' : 'Enviar enlace de confirmación' }}</button>
    <p class="registration-email-message" data-email-message role="status" aria-live="polite"></p>
    <noscript>Activa JavaScript para confirmar tu correo antes de completar el registro.</noscript>
</section>
@endif
