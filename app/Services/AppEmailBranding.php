<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AppEmailBranding
{
    public const SETTING_KEY = 'app_email_branding';

    public function defaults(): array
    {
        $themeColors = app(AppEmailTheme::class)->colors([]);

        return [
            'primary' => $themeColors['primary'],
            'accent' => $themeColors['accent'],
            'page' => $themeColors['page'],
            'support_email' => config('app.client_access_support_email', 'info@sefaruniversal.com'),
            'support_phone' => '+34 911 980 993',
            'support_name' => 'Atención al Representado',
            'brand_name' => 'Sefar Universal',
            'footer_text' => 'Sefar Universal · Derecho Genealogista',
            'logo_width' => 154,
            'logo_url' => '',
        ];
    }

    public function get(): array
    {
        $defaults = $this->defaults();
        $stored = $this->stored();
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        if (! is_array($stored)) {
            return $defaults;
        }

        return $this->normalize(array_merge($defaults, $stored));
    }

    public function saved(): ?array
    {
        $stored = $this->stored();
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        if (! is_array($stored)) {
            return null;
        }

        return $this->normalize(array_merge($this->defaults(), $stored));
    }

    public function save(array $branding): array
    {
        $normalized = $this->normalize(array_merge($this->defaults(), $branding));
        if (! Schema::hasTable('settings')) {
            throw ValidationException::withMessages(['branding' => 'No se puede guardar la identidad porque falta la tabla de configuración. Aplica las migraciones de la app e inténtalo de nuevo.']);
        }
        Setting::set(self::SETTING_KEY, json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $normalized;
    }

    private function stored(): mixed
    {
        return Schema::hasTable('settings') ? Setting::get(self::SETTING_KEY) : null;
    }

    public function normalize(array $branding): array
    {
        $values = $this->defaults();
        foreach (['primary', 'accent', 'page'] as $key) {
            if (isset($branding[$key]) && is_string($branding[$key]) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $branding[$key])) {
                $values[$key] = strtolower($branding[$key]);
            }
        }
        foreach (['support_name' => 80, 'brand_name' => 80, 'footer_text' => 160] as $key => $limit) {
            if (isset($branding[$key]) && is_string($branding[$key])) {
                $text = trim(strip_tags($branding[$key]));
                $values[$key] = mb_substr($text, 0, $limit);
            }
        }
        if (isset($branding['support_email']) && is_string($branding['support_email'])
            && filter_var($branding['support_email'], FILTER_VALIDATE_EMAIL)) {
            $values['support_email'] = trim($branding['support_email']);
        }
        if (isset($branding['support_phone']) && is_string($branding['support_phone'])
            && preg_match('/\A[+0-9().\-\s]{1,32}\z/', $branding['support_phone'])) {
            $values['support_phone'] = trim($branding['support_phone']);
        }
        if (isset($branding['logo_width']) && filter_var($branding['logo_width'], FILTER_VALIDATE_INT)
            && (int) $branding['logo_width'] >= 80 && (int) $branding['logo_width'] <= 240) {
            $values['logo_width'] = (int) $branding['logo_width'];
        }
        if (isset($branding['logo_url']) && is_string($branding['logo_url']) && $this->isSafeLogoUrl($branding['logo_url'])) {
            $values['logo_url'] = trim($branding['logo_url']);
        }

        return $values;
    }

    private function isSafeLogoUrl(string $url): bool
    {
        if ($url === '') {
            return true;
        }
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && filled($parts['host'] ?? null)
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment']);
    }
}
