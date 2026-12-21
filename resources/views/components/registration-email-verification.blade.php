@props(['autoSubmit' => false])
@if(app(\App\Services\RegistrationSecurity::class)->policy()['email_verification_required'])
<x-registration-email-assets />
<section class="registration-email-check {{ $autoSubmit ? 'registration-email-check--automatic' : '' }}" data-registration-email @if($autoSubmit) data-auto-submit="true" @endif data-send-url="{{ route('registration-email.send') }}" data-status-url="{{ route('registration-email.status') }}">
    @unless($autoSubmit)
    <strong>Confirma tu correo si es tu primer registro</strong>
    <p>Te enviaremos un enlace para confirmar tu dirección. Conserva esta pestaña abierta para continuar.</p>
    @endunless
    <x-turnstile action="registration_email" :response-field="false" appearance="interaction-only" />
    <button type="{{ $autoSubmit ? 'submit' : 'button' }}" class="btn btn-primary cfrSefar" data-email-send>{{ $autoSubmit ? 'Enviar enlace de verificación de correo' : 'Enviar enlace de confirmación' }}</button>
    <p class="registration-email-message" data-email-message role="status" aria-live="polite"></p>
    @if($autoSubmit)
        <div class="registration-email-wait" data-email-wait hidden>
            <p>Revisa tu correo <strong>sin cerrar esta ventana</strong> y haz clic en el enlace de verificación. Al confirmarlo, entrarás automáticamente a la app.</p>
            <p class="registration-email-countdown">El enlace vence en <span data-email-countdown role="timer" aria-live="off"></span></p>
        </div>
    @endif
    <noscript>Activa JavaScript para confirmar tu correo antes de completar el registro.</noscript>
</section>
@endif
