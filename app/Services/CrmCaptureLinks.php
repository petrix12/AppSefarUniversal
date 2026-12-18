<?php

namespace App\Services;

use App\Models\{CrmCaptureAsset, Lead, User};
use App\Support\CrmCaptureRecipient;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\{Crypt, Schema};
use Symfony\Component\Mime\Email;

class CrmCaptureLinks
{
    private const PURPOSE = 'crm-capture-prefill:v1';
    private const PROFILE_FIELDS = ['name', 'email', 'phone', 'nombres', 'apellidos', 'passport', 'date_of_birth', 'genero', 'pais_de_nacimiento', 'ciudad_de_nacimiento'];

    public function forEmail(string $email, array $defaults = [], ?User $client = null, ?Lead $lead = null): ?CrmCaptureRecipient
    {
        $email = $this->normalize($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return null;
        if ($client && (!$client->hasRole('Cliente') || $this->normalize($client->email) !== $email)) return null;
        if ($lead && $this->normalize($lead->email) !== $email) return null;

        if (!$client && !$lead) {
            $users = User::whereRaw('LOWER(TRIM(email)) = ?', [$email])->limit(2)->get();
            // Never expose an internal account or guess between duplicated contacts.
            if ($users->count() > 1 || $users->contains(fn ($user) => !$user->hasRole('Cliente'))) return null;
            $client = $users->first();
            if (!$client && Schema::hasTable('leads')) {
                $leads = Lead::whereRaw('LOWER(TRIM(email)) = ?', [$email])->limit(2)->get();
                if ($leads->count() > 1) return null;
                $lead = $leads->first();
            }
        }
        if ($client?->isClientAppAccessBlocked()) return null;
        $defaults = array_filter(array_intersect_key($defaults, array_flip(['name', 'phone'])), 'is_scalar');
        $defaults = array_map(fn ($value) => mb_substr((string) $value, 0, 300), $defaults);
        $defaults['email'] = $email;

        return new CrmCaptureRecipient($client, $lead, $defaults, now()->addDays(30)->timestamp);
    }

    public function forMessage(Email $message): ?CrmCaptureRecipient
    {
        // A shared To/CC/BCC message cannot carry any one person's private prefill.
        if (count($message->getTo()) !== 1 || $message->getCc() || $message->getBcc()) return null;
        $to = $message->getTo()[0];
        return $this->forEmail($to->getAddress(), ['name' => $to->getName()]);
    }

    public function url(CrmCaptureAsset $asset, CrmCaptureRecipient $recipient): string
    {
        $contact = $recipient->client ?: $recipient->lead;
        $payload = ['purpose' => self::PURPOSE, 'asset' => $asset->slug, 'expires_at' => $recipient->expiresAt,
            'client_id' => $recipient->client?->id, 'lead_id' => $recipient->lead?->id,
            'email_hash' => $contact ? hash('sha256', $this->normalize($contact->email)) : null, 'defaults' => $recipient->defaults];

        return route('crm.capture.public', ['slug' => $asset->slug, 'recipient_token' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR))]);
    }

    public function resolve(CrmCaptureAsset $asset, mixed $token): ?CrmCaptureRecipient
    {
        if ($token === null) return null;
        abort_unless(is_string($token) && $token !== '' && strlen($token) <= 6000, 403);
        try { $data = json_decode(Crypt::decryptString($token), true, 32, JSON_THROW_ON_ERROR); }
        catch (DecryptException|\JsonException $e) { abort(403, 'El enlace personal no es válido.'); }
        abort_unless(is_array($data) && ($data['purpose'] ?? null) === self::PURPOSE && ($data['asset'] ?? null) === $asset->slug, 403);
        abort_unless(is_int($data['expires_at'] ?? null) && $data['expires_at'] > now()->timestamp, 410, 'Este enlace ha vencido. Solicita un nuevo correo a Sefar Universal.');
        $client = !empty($data['client_id']) ? User::role('Cliente')->find($data['client_id']) : null;
        $lead = !empty($data['lead_id']) ? Lead::find($data['lead_id']) : null;
        $contact = $client ?: $lead;
        if (!empty($data['client_id']) || !empty($data['lead_id'])) {
            abort_unless($contact && hash_equals((string) ($data['email_hash'] ?? ''), hash('sha256', $this->normalize($contact->email))) && !$client?->isClientAppAccessBlocked(), 410, 'Este enlace ya no está disponible. Solicita uno nuevo a Sefar Universal.');
        }
        abort_unless(is_array($data['defaults'] ?? null) && is_string($data['defaults']['email'] ?? null), 403);
        return new CrmCaptureRecipient($client, $lead, $data['defaults'], $data['expires_at']);
    }

    public function answers(CrmCaptureAsset $asset, ?CrmCaptureRecipient $recipient): array
    {
        if (!$recipient || $asset->type !== 'form') return [];
        $values = $recipient->defaults;
        if ($recipient->client) {
            $values = array_merge($values, $recipient->client->only(self::PROFILE_FIELDS));
            if (!empty($values['date_of_birth'])) $values['date_of_birth'] = substr((string) $values['date_of_birth'], 0, 10);
        } elseif ($recipient->lead) {
            $values = array_merge($values, ['name' => $recipient->lead->nombre, 'email' => $recipient->lead->email, 'phone' => $recipient->lead->telefono, 'passport' => $recipient->lead->passport]);
        }
        foreach (['nombre' => 'name', 'telefono' => 'phone', 'first_name' => 'nombres', 'last_name' => 'apellidos'] as $alias => $key) $values[$alias] = $values[$key] ?? null;
        $answers = [];
        foreach ($asset->fields ?? [] as $field) {
            $value = $values[$field['key']] ?? null;
            // Consent checkboxes always require a fresh, explicit action.
            if ($field['type'] === 'checkbox' || !is_scalar($value)) continue;
            if ($field['type'] === 'select' && !in_array($value, $field['options'] ?? [], true)) continue;
            $answers[$field['key']] = (string) $value;
        }
        return $answers;
    }

    private function normalize(?string $email): string { return mb_strtolower(trim((string) $email)); }
}
