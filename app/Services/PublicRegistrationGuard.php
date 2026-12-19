<?php

namespace App\Services;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PublicRegistrationGuard
{
    public const NAME_FIELDS = ['name', 'nombres', 'apellidos', 'nombre', 'apellido', 'first_name', 'last_name', 'full_name', 'nombre_completo'];
    public const DEFAULT_NAME_TERMS = ['test', 'example', 'probe'];
    public const DEFAULT_EMAIL_TERMS = ['example', 'ex', 'test', 'probe', 'sefaruniversal', 'sefarvzla'];
    public const DEFAULT_EMAILS = ['qa17976502213516658@ex.com'];
    public const DEFAULT_EMAIL_DOMAINS = ['example.com', 'example.net', 'example.org', 'ex.com', 'sefaruniversal.eu', 'sefaruniversal.com', 'sefarvzla.com'];

    /** Only public submissions call this guard; existing records and staff imports are unchanged. */
    public function validate(array $input, array $nameFields = self::NAME_FIELDS, string $emailField = 'email', string $prefix = '', bool $checkHoneypot = true): void
    {
        foreach ($checkHoneypot ? ['registration_website', 'website'] : [] as $field) {
            if (array_key_exists($field, $input) && $input[$field] !== null && $input[$field] !== '') {
                $this->reject('honeypot_rejected', $prefix.$field, 'No se pudo validar la solicitud. Recarga el formulario e intenta de nuevo.');
            }
        }

        $policy = app(RegistrationSecurity::class)->policy();
        foreach ($nameFields as $field) {
            if (isset($input[$field]) && (!is_string($input[$field]) || mb_strlen($input[$field]) > 300)) {
                $this->reject('rejected', $prefix.$field, 'Introduce un nombre válido.');
            }
            if (isset($input[$field]) && $this->blockedName($input[$field], $policy['blocked_name_terms'])) {
                $this->reject('blocked_name', $prefix.$field, 'Introduce tu nombre y apellidos reales para continuar.');
            }
        }
        if (!isset($input[$emailField])) return;
        if (!is_string($input[$emailField])) $this->reject('rejected', $prefix.$emailField, 'Introduce una dirección de correo válida.');
        $email = mb_strtolower(trim($input[$emailField]));
        $domain = str_contains($email, '@') ? rtrim(substr(strrchr($email, '@'), 1), '.') : '';
        if ($domain !== '') $email = substr($email, 0, strrpos($email, '@') + 1).$domain;
        $blocked = in_array($email, $policy['blocked_emails'], true) || $this->blockedName($email, $policy['blocked_email_terms']);
        foreach ($policy['blocked_email_domains'] as $rule) {
            if ($domain !== '' && ($domain === $rule || str_ends_with($domain, '.'.$rule))) $blocked = true;
        }
        if ($blocked) $this->reject('blocked_email', $prefix.$emailField, 'Usa una dirección de correo válida para recibir nuestras comunicaciones.');
        if (app(EmailDeliveryPolicy::class)->blocked($email)) $this->reject('blocked_email', $prefix.$emailField, 'No podemos enviar mensajes a este correo. Usa otra dirección o contacta con Atención al Representado.');
    }

    public function blockedName(string $value, array $terms): bool
    {
        $terms = array_values(array_unique(array_filter(array_map(fn ($term) => $this->normalize($term), $terms))));
        if ($terms === []) return false;
        $words = preg_split('/[^\p{L}\p{N}]+/u', $this->normalize(mb_substr($value, 0, 1000)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = '';
        foreach ($words as $word) {
            // Numbers are common suffixes in automated names, e.g. TEST2 and 123probe.
            $word = preg_replace('/\p{N}+/u', '', $word);
            if ($this->containsOnlyTerms($word, $terms)) return true;
            if (mb_strlen($word) === 1) $initials .= $word;
            else {
                if ($this->containsOnlyTerms($initials, $terms)) return true;
                $initials = '';
            }
        }
        return $this->containsOnlyTerms($initials, $terms);
    }

    private function normalize(string $value): string
    {
        if (class_exists(\Normalizer::class)) $value = \Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value;
        $value = preg_replace('/\p{Cf}/u', '', $value) ?? $value;
        return mb_strtolower(Str::ascii($value));
    }

    private function containsOnlyTerms(string $word, array $terms): bool
    {
        if ($word === '') return false;
        // Bounded word segmentation avoids broad substring matches (e.g. the surname Testa).
        $length = strlen($word);
        $reachable = [0 => true];
        for ($offset = 0; $offset < $length; $offset++) {
            if (!isset($reachable[$offset])) continue;
            foreach ($terms as $term) {
                if (substr_compare($word, $term, $offset, strlen($term)) === 0) $reachable[$offset + strlen($term)] = true;
            }
        }
        return isset($reachable[$length]);
    }

    private function reject(string $outcome, string $field, string $message): never
    {
        if (app()->bound('request')) {
            $request = request();
            app(RegistrationSecurity::class)->start($request);
            $context = $request->attributes->get(RegistrationSecurity::CONTEXT);
            $context['outcome'] = $outcome;
            $request->attributes->set(RegistrationSecurity::CONTEXT, $context);
        }
        throw ValidationException::withMessages([$field => $message]);
    }
}
