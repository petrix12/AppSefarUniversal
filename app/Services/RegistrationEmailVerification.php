<?php

namespace App\Services;

use App\Mail\ConfirmRegistrationEmail;
use App\Models\{PendingRegistration, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Mail, RateLimiter, Schema};
use Illuminate\Validation\ValidationException;

class RegistrationEmailVerification
{
    public const SESSION = 'security.registration_email';
    public const PROOF = 'sefar.registration_email_proof';
    public const LIFETIME = 1200;

    private function normalize(string $email): string { return mb_strtolower(trim($email)); }
    private function proof(string $hash): ?PendingRegistration
    {
        if (!Schema::hasTable('pending_registrations')) return null;
        return PendingRegistration::where('token_hash', $hash)->where('expires_at', '>', now())->first();
    }
    private function binding(Request $request): string
    {
        $nonce = $request->session()->get(self::SESSION.'.nonce');
        if (!is_string($nonce)) { $nonce = bin2hex(random_bytes(32)); $request->session()->put(self::SESSION.'.nonce', $nonce); }
        return hash('sha256', $nonce);
    }

    public function existing(string $email): bool
    {
        return User::whereRaw('LOWER(TRIM(email)) = ?', [$this->normalize($email)])->exists();
    }

    public function verified(Request $request, string $email): bool
    {
        if (!$request->hasSession()) return false;
        $pending = $request->session()->get(self::SESSION.'.pending');
        if (!is_array($pending) || ($pending['email'] ?? '') !== $this->normalize($email)) return false;
        $proof = $this->proof($pending['hash']);
        return $proof && $proof->verified_at !== null
            && hash_equals($proof->email_hash, hash('sha256', $this->normalize($email)))
            && hash_equals($proof->session_hash, $this->binding($request));
    }

    public function requireVerified(Request $request, string $email, bool $allowExisting = false): void
    {
        if ($this->existing($email)) {
            if ($allowExisting) return;
            throw ValidationException::withMessages(['email' => 'Ya existe una cuenta con este correo. Inicia sesión para continuar.']);
        }
        if (!app(RegistrationSecurity::class)->policy()['email_verification_required']) return;
        if (!$this->verified($request, $email)) {
            app(RegistrationSecurity::class)->start($request);
            $context = $request->attributes->get(RegistrationSecurity::CONTEXT);
            $context['outcome'] = 'verification_required';
            $request->attributes->set(RegistrationSecurity::CONTEXT, $context);
            throw ValidationException::withMessages(['email' => 'Confirma tu correo antes de completar el registro. Pulsa «Enviar enlace de confirmación».']);
        }
        $request->attributes->set(self::PROOF, $request->session()->get(self::SESSION.'.pending.hash'));
    }

    /** Send only a confirmation link: no account, genealogy, purchase or welcome notice is created here. */
    public function begin(Request $request, string $email, bool $resend = false): array
    {
        $email = $this->normalize($email);
        if (!app(RegistrationSecurity::class)->policy()['email_verification_required'] || $this->existing($email)) return ['status' => 'ready'];
        if ($this->verified($request, $email)) return ['status' => 'ready'];
        $emailHash = hash('sha256', $email);
        return Cache::lock('registration-email.send.'.$emailHash, 10)->block(2, function () use ($request, $email, $emailHash, $resend) {
            // Traffic also clears expired rows if the scheduler was briefly unavailable.
            if (Cache::add('registration-email.prune', true, 300)) PendingRegistration::where('expires_at', '<=', now())->delete();
            $pending = $request->session()->get(self::SESSION.'.pending');
            if (!$resend && is_array($pending) && ($pending['email'] ?? '') === $email && $this->proof($pending['hash'])) {
                return ['status' => 'pending', 'expires_at' => $pending['expires_at']];
            }
            foreach (['cooldown' => [1, 60], 'hour' => [3, 3600]] as $period => [$limit, $seconds]) {
                $key = 'registration-email.'.$period.'.'.$emailHash;
                if (RateLimiter::tooManyAttempts($key, $limit)) throw ValidationException::withMessages(['email' => 'Ya enviamos un enlace recientemente. Espera antes de solicitar otro y revisa también la carpeta de spam.']);
            }
            foreach (['cooldown' => 60, 'hour' => 3600] as $period => $seconds) RateLimiter::hit('registration-email.'.$period.'.'.$emailHash, $seconds);
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token); $expires = now()->timestamp + self::LIFETIME;
            $proof = PendingRegistration::create(['email' => $email, 'email_hash' => $emailHash, 'token_hash' => $hash,
                'session_hash' => $this->binding($request), 'expires_at' => now()->addSeconds(self::LIFETIME)]);
            try { Mail::to($email)->send(new ConfirmRegistrationEmail(route('registration-email.confirm', ['token' => $token]), 20)); }
            catch (\Throwable $exception) { $proof->delete(); throw $exception; }
            PendingRegistration::where('email_hash', $emailHash)->where('session_hash', $proof->session_hash)->whereKeyNot($proof->id)->delete();
            $request->session()->put(self::SESSION.'.pending', ['email' => $email, 'hash' => $hash, 'expires_at' => $expires]);
            return ['status' => 'pending', 'expires_at' => $expires];
        });
    }

    public function confirm(string $token): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return false;
        if (!Schema::hasTable('pending_registrations')) return false;
        return DB::transaction(function () use ($token) {
            $proof = PendingRegistration::where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (!$proof) return false;
            if ($proof->expires_at->lte(now())) { $proof->delete(); return false; }
            if (!$proof->verified_at) $proof->update(['verified_at' => now()]);
            return true;
        });
    }

    public function status(Request $request): array
    {
        $pending = $request->session()->get(self::SESSION.'.pending');
        if (!is_array($pending)) return ['status' => 'none'];
        return ['status' => $this->verified($request, $pending['email']) ? 'ready' : (($pending['expires_at'] ?? 0) > now()->timestamp ? 'pending' : 'expired'),
            'email' => $pending['email'], 'expires_at' => $pending['expires_at']];
    }

    public function created(User $user): void
    {
        if (!app()->bound('request') || !request()->hasSession()) return;
        $request = request(); $hash = $request->attributes->get(self::PROOF);
        if (!is_string($hash)) return;
        $emailHash = hash('sha256', $this->normalize($user->email));
        DB::afterCommit(function () use ($emailHash, $request) {
            try {
                PendingRegistration::where('email_hash', $emailHash)->delete();
                $request->session()->forget(self::SESSION.'.pending');
            } catch (\Throwable) { /* The committed account must remain usable if cache cleanup fails. */ }
        });
    }
}
