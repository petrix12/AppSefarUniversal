<?php

namespace App\Http\Middleware;

use App\Services\{RegistrationCaptcha, RegistrationSecurity};
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyPublicCaptcha
{
    private const BANK_ACTIONS = [
        'quick-payments.store' => 'bank_checkout',
        'quick-payments.alias.store' => 'bank_checkout',
        'banca-online.checkout' => 'bank_checkout',
        'banca-online.checkout.country' => 'bank_checkout',
        'banca-online.payment.process' => 'bank_payment',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $path = trim($request->decodedPath(), '/');
        $submission = $request->isMethod('POST') && ($path === 'login' || in_array($path, config('registration_security.paths', []), true));
        $bankAction = $request->isMethod('POST') ? (self::BANK_ACTIONS[$request->route()?->getName()] ?? null) : null;
        $confirmation = $request->isMethod('POST') && $request->routeIs('registration-email.send');
        $google = $request->isMethod('GET') && in_array($request->route()?->getName(), ['login.google.redirect', 'register.v2.google.redirect'], true);
        if (!$submission && !$google && !$bankAction && !$confirmation) return $next($request);
        $captcha = app(RegistrationCaptcha::class); $settings = $captcha->settings();
        $action = $confirmation ? 'registration_email' : ($bankAction ?? ($path === 'login' ? 'login' : 'register'));
        if (!$settings['enabled']) { $captcha->track($request, $action, 'disabled'); return $next($request); }
        if ($google) {
            $grant = $request->session()->pull('security.google_captcha_grant');
            if (is_array($grant) && (int) ($grant['expires_at'] ?? 0) > now()->timestamp
                && hash_equals($captcha->fingerprint($settings), (string) ($grant['fingerprint'] ?? ''))) return $next($request);
        }
        if ($google && $captcha->ready($settings)) {
            $parameters = array_filter($request->only(['servicio', 'cantidad_alzada', 'antepasados', 'vinculo_antepasados']), fn ($value) => is_scalar($value) && strlen((string) $value) <= 200);
            $request->session()->put('security.google_captcha_destination', route($request->route()->getName(), $parameters, false));
            return response()->view('auth.captcha-google', ['siteKey' => $settings['site_key']])->header('Cache-Control', 'private, no-store');
        }
        try {
            if (!$captcha->ready($settings)) { $captcha->track($request, $action, 'not_ready'); throw new \RuntimeException('captcha_not_ready'); }
            if ($captcha->verify($request, $action, $settings)) return $next($request);
            $reason = 'captcha_rejected'; $status = 422; $message = 'Completa de nuevo la verificación de seguridad.';
        } catch (\Throwable) {
            $reason = 'captcha_unavailable'; $status = 503; $message = 'La verificación de seguridad no está disponible temporalmente. Intenta más tarde.';
        }
        $context = $request->attributes->get(RegistrationSecurity::CONTEXT);
        if (is_array($context)) { $context['outcome'] = $reason; $request->attributes->set(RegistrationSecurity::CONTEXT, $context); }
        $headers = ['Cache-Control' => 'private, no-store', 'X-Sefar-Protection' => $reason];
        if ($status === 503) $headers['Retry-After'] = '60';
        if ($request->expectsJson()) return response()->json(['message' => $message, 'errors' => ['captcha' => [$message]]], $status, $headers);
        if ($status === 422) return redirect()->back()->withErrors(['captcha' => $message])
            ->withInput($request->except(['password', 'password_confirmation', 'current_password', 'cf-turnstile-response']));
        return response()->view('errors.registration-protection', compact('status', 'message'), $status, $headers);
    }
}
