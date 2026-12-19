@props(['action' => 'register', 'siteKey' => null, 'preview' => false])
@php $captchaSettings = app(\App\Services\RegistrationCaptcha::class)->settings(); @endphp
@if($preview || $captchaSettings['enabled'])
    @if($siteKey ?: $captchaSettings['site_key'])
        <x-turnstile-scripts />
        @include('components.turnstile-widget', ['siteKey' => $siteKey ?: $captchaSettings['site_key'], 'action' => $action])
    @else
        <p role="alert" class="text-danger">La verificación de seguridad está pendiente de configuración.</p>
    @endif
    @isset($errors) @error('captcha')<p role="alert" class="text-danger mt-2">{{ $message }}</p>@enderror @endisset
@endif
