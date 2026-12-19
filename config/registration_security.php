<?php

return [
    'blocked_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('APP_BLOCKED_IPS', '68.164.180.177'))))),
    'blocked_name_terms' => \App\Services\PublicRegistrationGuard::DEFAULT_NAME_TERMS,
    'blocked_email_terms' => \App\Services\PublicRegistrationGuard::DEFAULT_EMAIL_TERMS,
    'blocked_emails' => \App\Services\PublicRegistrationGuard::DEFAULT_EMAILS,
    'blocked_email_domains' => \App\Services\PublicRegistrationGuard::DEFAULT_EMAIL_DOMAINS,
    'email_verification_required' => true,
    'paused' => (bool) env('PUBLIC_REGISTRATION_PAUSED', false),
    'per_minute' => (int) env('PUBLIC_REGISTRATION_PER_MINUTE', 5),
    'per_hour' => (int) env('PUBLIC_REGISTRATION_PER_HOUR', 20),
    'login_per_minute' => (int) env('PUBLIC_LOGIN_PER_MINUTE', 10),
    'login_per_hour' => (int) env('PUBLIC_LOGIN_PER_HOUR', 60),
    'capture_per_minute' => (int) env('PUBLIC_FORM_PER_MINUTE', 10),
    'capture_per_hour' => (int) env('PUBLIC_FORM_PER_HOUR', 60),
    'paths' => ['register', 'registerv2', 'registro-coordinador', 'registro/confirmacion/enviar'],
    'turnstile' => [
        'enabled' => (bool) env('TURNSTILE_ENABLED', false),
        'site_key' => env('TURNSTILE_SITE_KEY', ''),
        'secret_key' => env('TURNSTILE_SECRET_KEY', ''),
        'hostnames' => array_values(array_filter(array_map('trim', explode(',', (string) env('TURNSTILE_HOSTNAMES', parse_url((string) env('APP_URL', ''), PHP_URL_HOST) ?: ''))))),
    ],
];
