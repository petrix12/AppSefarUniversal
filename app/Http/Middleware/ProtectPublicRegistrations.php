<?php

namespace App\Http\Middleware;

use App\Services\RegistrationSecurity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, RateLimiter};
use Symfony\Component\HttpFoundation\Response;

class ProtectPublicRegistrations
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && in_array(trim($request->decodedPath(), '/'), ['banca-online-2026', 'pago-rapido'], true)) {
            if ($response = \App\Support\BankPaymentInput::sanitize($request)) return $response;
        }
        $security = app(RegistrationSecurity::class);
        $policy = $security->policy();
        $ip = $security->ip($request->ip());
        if ($ip && in_array($ip, $policy['blocked_ips'], true)) {
            $security->start($request);
            return $this->reject($request, 403, 'blocked_ip', 'Acceso denegado.');
        }
        $path = trim($request->decodedPath(), '/');
        $login = $path === 'login';
        $bank = in_array($path, ['banca-online-2026', 'pago-rapido'], true) || str_starts_with($path, 'banca-online-2026-anterior/');
        $capture = $bank || (bool) preg_match('~^api/capture/[a-f0-9-]{36}$~iD', $path);
        if (!$request->isMethod('POST') || (!$login && !$capture && $path !== 'registro/confirmacion/enviar' && !in_array($path, config('registration_security.paths', []), true))) return $next($request);
        $security->start($request);
        if (!$login && !$capture && $policy['paused']) return $this->reject($request, 503, 'paused', 'El registro está temporalmente en mantenimiento. Intenta de nuevo más tarde.', 300);

        try {
            $prefix = $login ? 'login_' : ($capture ? 'capture_' : '');
            $identity = $prefix.hash('sha256', $ip ?? 'unknown');
            $limits = ['minute' => [$policy[$prefix.'per_minute'], 60], 'hour' => [$policy[$prefix.'per_hour'], 3600]];
            $retry = Cache::lock('registration-security.claim.'.$identity, 5)->block(2, function () use ($identity, $limits) {
                $retry = 0;
                foreach ($limits as $name => [$maximum, $seconds]) {
                    $key = 'registration-security.'.$name.'.'.$identity;
                    if (RateLimiter::tooManyAttempts($key, $maximum)) $retry = max($retry, RateLimiter::availableIn($key));
                }
                if ($retry === 0) foreach ($limits as $name => [$maximum, $seconds]) RateLimiter::hit('registration-security.'.$name.'.'.$identity, $seconds);
                return $retry;
            });
            if ($retry > 0) return $this->reject($request, 429, 'throttled', 'Has realizado varios intentos. Espera antes de volver a intentarlo.', $retry);
        } catch (\Throwable) {
            return $this->reject($request, 503, 'limiter_unavailable', 'No podemos procesar la solicitud temporalmente. Intenta más tarde.', 60);
        }
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        app(RegistrationSecurity::class)->record($request, $response->getStatusCode());
    }

    private function reject(Request $request, int $status, string $outcome, string $message, ?int $retry = null): Response
    {
        $context = $request->attributes->get(RegistrationSecurity::CONTEXT);
        $context['outcome'] = $outcome;
        $request->attributes->set(RegistrationSecurity::CONTEXT, $context);
        $headers = ['Cache-Control' => 'private, no-store', 'X-Sefar-Protection' => $outcome];
        if ($retry !== null) $headers['Retry-After'] = (string) max(1, $retry);
        return $request->expectsJson() ? response()->json(['message' => $message], $status, $headers)
            : response()->view('errors.registration-protection', compact('status', 'message'), $status, $headers);
    }
}
