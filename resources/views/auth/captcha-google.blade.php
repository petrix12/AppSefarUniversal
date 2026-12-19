<x-guest-layout>
    <x-sefar-auth-shell card-id="google-captcha-title" card-title="Verificación de seguridad" card-eyebrow="Sefar Universal">
        <p>Completa esta verificación para continuar con Google.</p>
        <x-validation-errors />
        <form method="POST" action="{{ route('security.google-captcha') }}">
            @csrf
            <x-turnstile action="google_login" :site-key="$siteKey" :preview="true" />
            <button type="submit" class="sefar-login-button">Continuar con Google</button>
        </form>
    </x-sefar-auth-shell>
</x-guest-layout>
