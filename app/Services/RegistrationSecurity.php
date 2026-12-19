<?php

namespace App\Services;

use App\Models\{RegistrationSecurityEvent, Setting, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Log, Schema};
use Illuminate\Support\Str;

class RegistrationSecurity
{
    public const CONTEXT = 'sefar.registration_security';
    public const CACHE = 'registration-security.policy.v1';

    public function policy(): array
    {
        $defaults = ['blocked_ips' => config('registration_security.blocked_ips', []), 'paused' => false,
            'blocked_name_terms' => config('registration_security.blocked_name_terms', PublicRegistrationGuard::DEFAULT_NAME_TERMS),
            'blocked_email_terms' => config('registration_security.blocked_email_terms', PublicRegistrationGuard::DEFAULT_EMAIL_TERMS),
            'blocked_emails' => config('registration_security.blocked_emails', PublicRegistrationGuard::DEFAULT_EMAILS),
            'blocked_email_domains' => config('registration_security.blocked_email_domains', PublicRegistrationGuard::DEFAULT_EMAIL_DOMAINS),
            'email_verification_required' => config('registration_security.email_verification_required', true),
            'per_minute' => config('registration_security.per_minute', 5), 'per_hour' => config('registration_security.per_hour', 20),
            'login_per_minute' => config('registration_security.login_per_minute', 10), 'login_per_hour' => config('registration_security.login_per_hour', 60),
            'capture_per_minute' => config('registration_security.capture_per_minute', 10), 'capture_per_hour' => config('registration_security.capture_per_hour', 60)];
        try {
            $saved = Cache::remember(self::CACHE, 30, function () {
                $settings = Schema::hasTable('settings') ? json_decode((string) Setting::get('security.registrations', ''), true) : [];
                return is_array($settings) ? $settings : [];
            });
            if (is_array($saved)) $defaults = array_replace($defaults, array_intersect_key($saved, $defaults));
        } catch (\Throwable) {
            // Environment protections remain available even if settings storage is unavailable.
        }
        $defaults['paused'] = (bool) $defaults['paused'] || (bool) config('registration_security.paused');
        $defaults['per_minute'] = max(1, min(60, (int) $defaults['per_minute']));
        $defaults['per_hour'] = max(1, min(1000, (int) $defaults['per_hour']));
        $defaults['login_per_minute'] = max(1, min(60, (int) $defaults['login_per_minute']));
        $defaults['login_per_hour'] = max(1, min(1000, (int) $defaults['login_per_hour']));
        $defaults['capture_per_minute'] = max(1, min(60, (int) $defaults['capture_per_minute']));
        $defaults['capture_per_hour'] = max(1, min(1000, (int) $defaults['capture_per_hour']));
        $defaults['blocked_ips'] = array_values(array_filter(array_map(fn ($ip) => is_string($ip) ? $this->ip($ip) : null,
            is_array($defaults['blocked_ips']) ? $defaults['blocked_ips'] : [])));
        $defaults['email_verification_required'] = (bool) $defaults['email_verification_required'];
        foreach (['blocked_name_terms', 'blocked_email_terms', 'blocked_emails', 'blocked_email_domains'] as $field) {
            $defaults[$field] = array_slice(array_values(array_unique(array_filter(array_map(
                fn ($value) => is_string($value) ? mb_strtolower(rtrim(trim(mb_substr($value, 0, 254)), in_array($field, ['blocked_name_terms', 'blocked_email_terms'], true) ? '' : '.')) : '',
                is_array($defaults[$field]) ? $defaults[$field] : []
            )))), 0, 100);
        }
        return $defaults;
    }

    public function ip(?string $value): ?string
    {
        $value = trim((string) $value);
        if (str_starts_with(strtolower($value), '::ffff:') && filter_var(substr($value, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $value = substr($value, 7);
        return filter_var($value, FILTER_VALIDATE_IP) ? inet_ntop(inet_pton($value)) : null;
    }

    public function start(Request $request): void
    {
        if ($request->attributes->has(self::CONTEXT)) return;
        $referrer = parse_url((string) $request->headers->get('referer'));
        $referrer = is_array($referrer) && isset($referrer['host']) ? $referrer['host'].($referrer['path'] ?? '') : null;
        if ($referrer) $referrer = $this->redactCapabilities($referrer);
        $request->attributes->set(self::CONTEXT, [
            'request_id' => (string) Str::uuid(), 'user_id' => null, 'ip_address' => $this->ip($request->ip()),
            'peer_ip' => $this->ip($request->server('REMOTE_ADDR')), 'trusted_proxy' => $request->isFromTrustedProxy(),
            'method' => $request->method(), 'path' => '/'.mb_substr($this->redactCapabilities($request->decodedPath()), 0, 249),
            'service' => is_scalar($request->input('servicio')) ? mb_substr((string) $request->input('servicio'), 0, 200) : null,
            'referrer' => $referrer ? mb_substr($referrer, 0, 500) : null,
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'outcome' => 'submitted', 'sampled' => false, 'occurred_at' => now(),
        ]);
    }

    public function userCreated(User $user): void
    {
        if (!app()->bound('request')) return;
        $request = app('request');
        $context = $request->attributes->get(self::CONTEXT);
        if (!is_array($context) || $request->attributes->get(self::CONTEXT.'.recorded')) return;
        $context['user_id'] = $user->id;
        $context['outcome'] = 'created';
        if (filled($user->servicio)) $context['service'] = mb_substr((string) $user->servicio, 0, 200);
        $request->attributes->set(self::CONTEXT, $context);
    }

    public function record(Request $request, int $status): void
    {
        $context = $request->attributes->get(self::CONTEXT);
        if (!is_array($context) || $request->attributes->get(self::CONTEXT.'.recorded')) return;
        $request->attributes->set(self::CONTEXT.'.recorded', true);
        $context['status_code'] = $status;
        if ($context['outcome'] === 'submitted' && $context['path'] === '/login' && $status < 400 && $request->user()) {
            $context['user_id'] = $request->user()->id;
            $context['outcome'] = 'authenticated';
        }
        if ($context['outcome'] === 'created') {
            try {
                $created = User::select('id', 'servicio')->find($context['user_id']);
                if (!$created) { $context['user_id'] = null; $context['outcome'] = 'rejected'; }
                elseif (filled($created->servicio)) $context['service'] = mb_substr((string) $created->servicio, 0, 200);
            } catch (\Throwable) { return; }
        }
        if ($context['outcome'] === 'submitted') $context['outcome'] = $status >= 400 ? 'rejected' : 'not_created';
        // Limit audit writes during floods. Allowed submissions retain their individual events.
        if (in_array($context['outcome'], ['blocked_ip', 'paused', 'throttled', 'limiter_unavailable', 'captcha_rejected', 'captcha_unavailable',
            'blocked_name', 'blocked_email', 'honeypot_rejected', 'verification_required'], true)) {
            $key = 'registration-security.log.'.hash('sha256', ($context['ip_address'] ?? '').'|'.$context['outcome']);
            try { if (!Cache::add($key, true, 60)) return; } catch (\Throwable) { return; }
            $context['sampled'] = true;
        }
        $logContext = $context;
        if (is_array($captcha = $request->attributes->get(RegistrationCaptcha::CONTEXT))) $logContext['captcha'] = $captcha;
        try { Log::channel('registration_security')->info('Solicitud de acceso público.', $logContext); } catch (\Throwable) {}
        try {
            if (Schema::hasTable('registration_security_events')) RegistrationSecurityEvent::firstOrCreate(['request_id' => $context['request_id']], $context);
        } catch (\Throwable) {
            // Monitoring must not break the protection or turn a rejected request into a 500 email.
        }
    }

    private function redactCapabilities(string $value): string
    {
        $value = preg_replace('~((?:^|/)(?:banca-online-2026-anterior/(?:pago|gracias)|pago-rapido|presupuesto)/)[^/?#]+~i', '$1[oculto]', $value);
        return preg_replace('~[a-f0-9]{32,}~i', '[oculto]', $value);
    }
}
