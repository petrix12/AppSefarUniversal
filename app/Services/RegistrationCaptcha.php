<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Crypt, Http, Schema};
use Illuminate\Support\Str;

class RegistrationCaptcha
{
    public const KEYS = ['site_key', 'secret_key', 'hostnames', 'enabled', 'fingerprint'];

    public function settings(): array
    {
        $config = config('registration_security.turnstile', []);
        $result = ['site_key' => $config['site_key'] ?? '', 'secret_key' => $config['secret_key'] ?? '',
            'hostnames' => $config['hostnames'] ?? [], 'enabled' => (bool) ($config['enabled'] ?? false), 'fingerprint' => ''];
        if (Schema::hasTable('settings')) {
            $saved = Setting::whereIn('key', array_map(fn ($key) => 'security.turnstile.'.$key, self::KEYS))->pluck('value', 'key');
            foreach (['site_key', 'fingerprint'] as $key) if ($saved->has('security.turnstile.'.$key)) $result[$key] = $saved['security.turnstile.'.$key];
            if ($saved->has('security.turnstile.enabled')) $result['enabled'] = $result['enabled'] || $saved['security.turnstile.enabled'] === '1';
            if ($saved->has('security.turnstile.hostnames')) $result['hostnames'] = json_decode($saved['security.turnstile.hostnames'], true) ?: [];
            if ($saved->has('security.turnstile.secret_key')) {
                try { $result['secret_key'] = Crypt::decryptString($saved['security.turnstile.secret_key']); }
                catch (\Throwable) { $result['secret_key'] = ''; }
            }
        }
        return $result;
    }

    public function fingerprint(array $settings): string
    {
        return hash('sha256', json_encode([$settings['site_key'], $settings['secret_key'], $settings['hostnames']], JSON_THROW_ON_ERROR));
    }

    public function ready(?array $settings = null): bool
    {
        $settings ??= $this->settings();
        return filled($settings['site_key']) && filled($settings['secret_key']) && !empty($settings['hostnames'])
            && (hash_equals($this->fingerprint($settings), $settings['fingerprint']) || (bool) config('registration_security.turnstile.enabled'));
    }

    public function verify(Request $request, string $action, ?array $settings = null): bool
    {
        $settings ??= $this->settings();
        $token = $request->input('cf-turnstile-response');
        if (!is_string($token) || trim($token) === '' || strlen($token) > 2048) return false;
        $cacheKey = 'turnstile.used.'.hash('sha256', $token);
        if (Cache::has($cacheKey)) return false;
        $response = Http::asForm()->connectTimeout(3)->timeout(10)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
            'secret' => $settings['secret_key'], 'response' => $token, 'remoteip' => $request->ip(), 'idempotency_key' => (string) Str::uuid(),
        ])->throw()->json();
        if (!is_array($response) || ($response['success'] ?? null) !== true || ($response['action'] ?? '') !== $action
            || !in_array(strtolower((string) ($response['hostname'] ?? '')), array_map('strtolower', $settings['hostnames']), true)) return false;
        // Claim locally too: Cloudflare's cross-region reuse detection is eventually consistent.
        return Cache::add($cacheKey, true, 310);
    }
}
