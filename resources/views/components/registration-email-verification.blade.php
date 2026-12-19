@if(app(\App\Services\RegistrationSecurity::class)->policy()['email_verification_required'])
<x-registration-email-assets />
<section class="registration-email-check" data-registration-email data-send-url="{{ route('registration-email.send') }}" data-status-url="{{ route('registration-email.status') }}">
    <strong>Confirma tu correo si es tu primer registro</strong>
    <p>Te enviaremos un enlace para confirmar tu dirección. Conserva esta pestaña abierta para continuar.</p>
    <x-turnstile action="registration_email" :response-field="false" appearance="interaction-only" />
    <button type="button" class="btn btn-primary cfrSefar" data-email-send>Enviar enlace de confirmación</button>
    <p class="registration-email-message" data-email-message role="status" aria-live="polite"></p>
    <noscript>Activa JavaScript para confirmar tu correo antes de completar el registro.</noscript>
</section>
@endif
