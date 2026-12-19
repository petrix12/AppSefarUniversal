@props(['action' => 'register', 'siteKey' => null, 'preview' => false])
@php $captchaSettings = app(\App\Services\RegistrationCaptcha::class)->settings(); @endphp
@if($preview || $captchaSettings['enabled'])
    @if($siteKey ?: $captchaSettings['site_key'])
        @once
            <script src="{{ asset('js/sefar-turnstile.js') }}"></script>
            <script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&amp;onload=sefarTurnstileReady" async defer></script>
        @endonce
        <div class="mt-4 mb-3" style="max-width:100%;min-width:0;display:flex;justify-content:center;margin:1rem 0">
            <div class="cf-turnstile" data-sefar-turnstile data-sitekey="{{ $siteKey ?: $captchaSettings['site_key'] }}" data-action="{{ $action }}" data-size="flexible" data-theme="auto" style="width:100%;max-width:100%;min-width:0;display:flex;justify-content:center"></div>
        </div>
    @else
        <p role="alert" class="text-danger">La verificación de seguridad está pendiente de configuración.</p>
    @endif
    @isset($errors) @error('captcha')<p role="alert" class="text-danger mt-2">{{ $message }}</p>@enderror @endisset
@endif
