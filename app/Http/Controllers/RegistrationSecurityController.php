<?php

namespace App\Http\Controllers;

use App\Models\{RegistrationSecurityEvent, Setting};
use App\Services\{RegistrationCaptcha, RegistrationSecurity};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Crypt, DB, Schema};
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RegistrationSecurityController extends Controller
{
    public const OUTCOMES = ['created' => 'Cuenta creada', 'not_created' => 'Sin cuenta nueva', 'rejected' => 'Solicitud rechazada',
        'blocked_ip' => 'IP bloqueada', 'paused' => 'Registros en pausa', 'throttled' => 'Límite de intentos',
        'limiter_unavailable' => 'Protección no disponible', 'captcha_rejected' => 'Verificación rechazada', 'captcha_unavailable' => 'CAPTCHA no disponible',
        'authenticated' => 'Sesión iniciada', 'form_submitted' => 'Formulario recibido', 'cta_executed' => 'CTA ejecutado',
        'blocked_name' => 'Nombre de prueba bloqueado', 'blocked_email' => 'Correo bloqueado', 'honeypot_rejected' => 'Campo antirrobot completado',
        'verification_required' => 'Confirmación de correo pendiente', 'verification_sent' => 'Enlace de confirmación enviado'];

    public function listing(Request $request, RegistrationSecurity $security, RegistrationCaptcha $captcha)
    {
        $this->authorizeManagement($request);
        $filters = $request->validate(['ip' => ['nullable', 'ip'], 'service' => ['nullable', 'string', 'max:200'],
            'outcome' => ['nullable', Rule::in(array_keys(self::OUTCOMES))], 'hours' => ['nullable', Rule::in([24, 72, 168])]]);
        $filters['hours'] = (int) ($filters['hours'] ?? 24);
        $ready = Schema::hasTable('registration_security_events');
        $events = null; $ips = collect(); $services = collect(); $total = 0;
        if ($ready) {
            $query = RegistrationSecurityEvent::where('occurred_at', '>=', now()->subHours($filters['hours']))
                ->when($filters['ip'] ?? null, fn ($q, $ip) => $q->where('ip_address', $security->ip($ip)))
                ->when($filters['service'] ?? null, fn ($q, $service) => $q->where('service', $service))
                ->when($filters['outcome'] ?? null, fn ($q, $outcome) => $q->where('outcome', $outcome));
            $total = (clone $query)->count();
            $ips = (clone $query)->whereNotNull('ip_address')->select('ip_address')->selectRaw('COUNT(*) as total')
                ->selectRaw('MAX(occurred_at) as last_seen')->groupBy('ip_address')->orderByDesc('total')->limit(20)->get();
            $services = RegistrationSecurityEvent::whereNotNull('service')->where('occurred_at', '>=', now()->subDays(7))->distinct()->orderBy('service')->limit(150)->pluck('service');
            $events = $query->with('user:id,name,email')->latest('id')->paginate(30)->withQueryString();
        }
        $captchaSettings = $captcha->settings(); unset($captchaSettings['secret_key'], $captchaSettings['fingerprint']);
        return response()->view('admin.registration-security', compact('filters', 'ready', 'events', 'ips', 'services', 'total', 'captchaSettings') + [
            'policy' => $security->policy(), 'currentIp' => $security->ip($request->ip()), 'outcomes' => self::OUTCOMES,
            'captchaReady' => $captcha->ready(), 'pauseForced' => (bool) config('registration_security.paused'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, RegistrationSecurity $security)
    {
        $this->authorizeManagement($request);
        $data = $request->validate(['blocked_ips' => ['nullable', 'string', 'max:6000'], 'paused' => ['required', 'boolean'],
            'blocked_name_terms' => ['sometimes', 'nullable', 'string', 'max:6500'],
            'blocked_email_terms' => ['sometimes', 'nullable', 'string', 'max:6500'],
            'email_verification_required' => ['sometimes', 'required', 'boolean'],
            'blocked_emails' => ['sometimes', 'nullable', 'string', 'max:26000'],
            'blocked_email_domains' => ['sometimes', 'nullable', 'string', 'max:26000'],
            'per_minute' => ['required', 'integer', 'min:1', 'max:60'], 'per_hour' => ['required', 'integer', 'min:1', 'max:1000'],
            'login_per_minute' => ['required', 'integer', 'min:1', 'max:60'], 'login_per_hour' => ['required', 'integer', 'min:1', 'max:1000'],
            'capture_per_minute' => ['sometimes', 'required', 'integer', 'min:1', 'max:60'], 'capture_per_hour' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000']]);
        $ips = [];
        foreach (preg_split('/[\s,;]+/', trim($data['blocked_ips'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $input) {
            $ip = $security->ip($input);
            if (!$ip) throw ValidationException::withMessages(['blocked_ips' => 'Usa direcciones IPv4 o IPv6 completas, separadas por líneas.']);
            if ($ip === $security->ip($request->ip())) throw ValidationException::withMessages(['blocked_ips' => 'Esta es la IP de tu sesión actual. No se puede bloquear desde esta pantalla.']);
            $ips[$ip] = $ip;
        }
        if (count($ips) > 100) throw ValidationException::withMessages(['blocked_ips' => 'Añade como máximo 100 direcciones.']);
        $data['blocked_ips'] = array_values($ips);
        foreach (['blocked_name_terms', 'blocked_email_terms', 'blocked_emails', 'blocked_email_domains'] as $field) {
            if (!array_key_exists($field, $data)) continue;
            $entries = array_values(array_unique(array_map('mb_strtolower', preg_split('/[\s,;]+/u', trim($data[$field] ?? ''), -1, PREG_SPLIT_NO_EMPTY))));
            if ($field === 'blocked_email_domains') $entries = array_values(array_unique(array_map(fn ($entry) => rtrim($entry, '.'), $entries)));
            if (count($entries) > 100) throw ValidationException::withMessages([$field => 'Añade como máximo 100 entradas por lista.']);
            foreach ($entries as $entry) {
                $valid = match ($field) {
                    'blocked_name_terms', 'blocked_email_terms' => preg_match('/^[\p{L}\p{M}]{2,60}$/uD', $entry),
                    'blocked_emails' => strlen($entry) <= 254 && !str_contains($entry, '*') && filter_var($entry, FILTER_VALIDATE_EMAIL),
                    default => strlen($entry) <= 253 && str_contains($entry, '.') && filter_var($entry, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME),
                };
                if (!$valid) throw ValidationException::withMessages([$field => 'Revisa las entradas: usa palabras completas, direcciones de correo o dominios sin rutas, según la lista.']);
            }
            $data[$field] = $entries;
        }
        $data += array_intersect_key($security->policy(), array_flip(['capture_per_minute', 'capture_per_hour', 'blocked_name_terms', 'blocked_email_terms', 'blocked_emails', 'blocked_email_domains', 'email_verification_required']));
        Setting::set('security.registrations', json_encode($data, JSON_THROW_ON_ERROR));
        Setting::set('security.registrations.updated_by', (string) $request->user()->id);
        Cache::forget(RegistrationSecurity::CACHE);
        return back()->with('success', 'Bloqueos por IP, nombres y correos, pausa y límites actualizados.');
    }

    public function captchaCredentials(Request $request, RegistrationCaptcha $captcha)
    {
        $this->authorizeManagement($request);
        $data = $request->validate(['turnstile_site_key' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/'],
            'turnstile_secret' => ['nullable', 'string', 'max:500'], 'turnstile_hostnames' => ['required', 'string', 'max:2000']]);
        $settings = $captcha->settings();
        $candidate = $settings;
        $candidate['site_key'] = trim($data['turnstile_site_key']);
        if (filled($data['turnstile_secret'] ?? null)) $candidate['secret_key'] = trim($data['turnstile_secret']);
        if (blank($candidate['secret_key'])) throw ValidationException::withMessages(['turnstile_secret' => 'Introduce la clave secreta de Turnstile.']);
        $hosts = array_unique(array_map(fn ($host) => strtolower(rtrim($host, '.')), preg_split('/[\s,;]+/', trim($data['turnstile_hostnames']), -1, PREG_SPLIT_NO_EMPTY)));
        foreach ($hosts as $host) if (!preg_match('/^(?:localhost|(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(?:\.(?!-)[a-z0-9-]{1,63}(?<!-))+)$/D', $host)) {
            throw ValidationException::withMessages(['turnstile_hostnames' => 'Introduce los dominios autorizados, sin https, puertos ni rutas.']);
        }
        $candidate['hostnames'] = array_values($hosts);
        if (app()->environment('production') && $captcha->usesTestKeys($candidate)) {
            throw ValidationException::withMessages(['turnstile_site_key' => 'Las claves de prueba de Cloudflare no se admiten en producción. Usa las claves reales de tu widget.']);
        }
        $changed = !hash_equals($captcha->fingerprint($settings), $captcha->fingerprint($candidate));
        if ($changed && $settings['enabled']) throw ValidationException::withMessages(['turnstile_site_key' => 'Desactiva Turnstile desde esta pantalla antes de cambiar sus claves. Puedes pausar los registros mientras las pruebas.']);
        DB::transaction(function () use ($candidate, $changed) {
            Setting::set('security.turnstile.site_key', $candidate['site_key']);
            Setting::set('security.turnstile.secret_key', Crypt::encryptString($candidate['secret_key']));
            Setting::set('security.turnstile.hostnames', json_encode($candidate['hostnames'], JSON_THROW_ON_ERROR));
            if ($changed) Setting::set('security.turnstile.fingerprint', '');
        });
        return back()->with('success', 'Claves guardadas. Completa la prueba de Turnstile antes de activarlo.');
    }

    public function captchaTest(Request $request, RegistrationCaptcha $captcha)
    {
        $this->authorizeManagement($request);
        $settings = $captcha->settings();
        try { $valid = filled($settings['site_key']) && filled($settings['secret_key']) && $captcha->verify($request, 'security_settings', $settings); }
        catch (\Throwable) { $valid = false; }
        if (!$valid) throw ValidationException::withMessages(['captcha' => 'No se pudo confirmar Turnstile. Comprueba las claves, los dominios autorizados y completa una nueva verificación.']);
        Setting::set('security.turnstile.fingerprint', $captcha->fingerprint($settings));
        return back()->with('success', 'Prueba de Turnstile confirmada. Ya puedes activarlo para registro e inicio de sesión.');
    }

    public function captchaEnable(Request $request, RegistrationCaptcha $captcha)
    {
        $this->authorizeManagement($request);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        if ($data['enabled'] && !$captcha->ready()) throw ValidationException::withMessages(['captcha' => 'Guarda las claves y realiza primero la prueba de Turnstile.']);
        if (!$data['enabled'] && config('registration_security.turnstile.enabled')) throw ValidationException::withMessages(['captcha' => 'Turnstile está activado desde TURNSTILE_ENABLED. Actualiza esa configuración del servidor para desactivarlo.']);
        Setting::set('security.turnstile.enabled', $data['enabled'] ? '1' : '0');
        return back()->with('success', $data['enabled'] ? 'Turnstile activado para registros, inicio de sesión, Google, banca online y todos los formularios y CTAs públicos.' : 'Turnstile desactivado. Los límites por IP y bloqueos continúan activos.');
    }

    public function googleCaptcha(Request $request, RegistrationCaptcha $captcha)
    {
        $settings = $captcha->settings();
        $destination = $request->session()->get('security.google_captcha_destination');
        abort_unless(is_string($destination) && preg_match('~^/(?:auth/google|registerv2/google)(?:\?|$)~', $destination), 400);
        try { $valid = !$settings['enabled'] || ($captcha->ready($settings) && $captcha->verify($request, 'google_login', $settings)); }
        catch (\Throwable) { $valid = false; }
        if (!$valid) throw ValidationException::withMessages(['captcha' => 'Completa de nuevo la verificación de seguridad.']);
        $request->session()->forget('security.google_captcha_destination');
        $request->session()->put('security.google_captcha_grant', [
            'expires_at' => now()->addMinutes(5)->timestamp,
            'fingerprint' => $captcha->fingerprint($settings),
        ]);
        return redirect($destination);
    }
    private function authorizeManagement(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && !$user->hasRole('Cliente') && ($user->hasRole('Administrador') || $user->isSuperadmin()), 403);
    }

}
