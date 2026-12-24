<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class CosBanner
{
    private const PREFIX = 'cos.banner.';

    public function configuration(): array
    {
        if (! Schema::hasTable('settings')) {
            return ['image' => null, 'url' => null, 'alt' => '', 'enabled' => false];
        }

        $image = Setting::get(self::PREFIX.'image');
        $url = Setting::get(self::PREFIX.'url');
        return [
            'image' => is_string($image) && $image !== '' ? $image : null,
            'url' => $this->safeUrl($url),
            'alt' => mb_substr((string) Setting::get(self::PREFIX.'alt', ''), 0, 160),
            'enabled' => Setting::get(self::PREFIX.'enabled') === '1',
        ];
    }

    public function save(string $image, ?string $url, string $alt, bool $enabled): void
    {
        if (! Schema::hasTable('settings')) {
            abort(503, 'La configuración del COS no está disponible.');
        }

        DB::transaction(function () use ($image, $url, $alt, $enabled): void {
            Setting::set(self::PREFIX.'image', $image);
            Setting::set(self::PREFIX.'url', $url ?: '');
            Setting::set(self::PREFIX.'alt', mb_substr(trim($alt), 0, 160));
            Setting::set(self::PREFIX.'enabled', $enabled ? '1' : '0');
        });
    }

    public function safeUrl(?string $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }
}
