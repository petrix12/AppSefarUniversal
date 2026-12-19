<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Crypt, Http, Schema};
use Illuminate\Support\Str;

class RegistrationCaptcha
{
    public const CONTEXT = 'sefar.registration_captcha';
    public const KEYS = ['site_key', 'secret_key', 'hostnames', 'enabled', 'fingerprint'];
    private const TEST_SITE_KEYS = ['1x00000000000000000000AA', '2x00000000000000000000AB', '1x00000000000000000000BB', '2x00000000000000000000BB', '3x00000000000000000000FF'];
    private const TEST_SECRET_KEYS = ['1x0000000000000000000000000000000AA', '2x0000000000000000000000000000000AA', '3x0000000000000000000000000000000AA'];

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
            && !($this->usesTestKeys($settings) && app()->environment('production'))
            && (hash_equals($this->fingerprint($settings), $settings['fingerprint']) || (bool) config('registration_security.turnstile.enabled'));
    }

    public function usesTestKeys(array $settings): bool
    {
        return in_array($settings['site_key'] ?? '', self::TEST_SITE_KEYS, true)
            || in_array($settings['secret_key'] ?? '', self::TEST_SECRET_KEYS, true);
    }

    public function track(Request $request, string $action, string $result, array $codes = []): bool
    {
        $codes = array_slice(array_values(array_filter($codes, fn ($code) => is_string($code) && preg_match('/^[a-z0-9-]{1,80}$/D', $code))), 0, 10);
        $request->attributes->set(self::CONTEXT, ['action' => $action, 'result' => $result, 'error_codes' => $codes]);
        return $result === 'passed';
    }

    public function verify(Request $request, string $action, ?array $settings = null): bool
    {
        $settings ??= $this->settings();
        if (app()->environment('production') && $this->usesTestKeys($settings)) return $this->track($request, $action, 'test_keys_rejected');
        $token = $request->input('cf-turnstile-response');
        if (!is_string($token) || trim($token) === '' || strlen($token) > 2048) return $this->track($request, $action, 'missing_or_invalid_token');
        $cacheKey = 'turnstile.used.'.hash('sha256', $token);
        try {
            if (Cache::has($cacheKey)) return $this->track($request, $action, 'reused_token');
            $response = Http::asForm()->connectTimeout(3)->timeout(10)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => $settings['secret_key'], 'response' => $token, 'remoteip' => $request->ip(), 'idempotency_key' => (string) Str::uuid(),
            ])->throw()->json();
            $codes = is_array($response) && is_array($response['error-codes'] ?? null) ? $response['error-codes'] : [];
            if (!is_array($response) || ($response['success'] ?? null) !== true) return $this->track($request, $action, 'rejected', $codes);
            if (($response['action'] ?? '') !== $action) return $this->track($request, $action, 'action_mismatch', $codes);
            if (!is_string($response['hostname'] ?? null) || !in_array(strtolower($response['hostname']), array_map('strtolower', $settings['hostnames']), true)) {
                return $this->track($request, $action, 'hostname_mismatch', $codes);
            }
            // Claim locally too: Cloudflare's cross-region reuse detection is eventually consistent.
            return $this->track($request, $action, Cache::add($cacheKey, true, 310) ? 'passed' : 'reused_token', $codes);
        } catch (\Throwable $exception) {
            $this->track($request, $action, 'unavailable');
            throw $exception;
        }
    }
}
