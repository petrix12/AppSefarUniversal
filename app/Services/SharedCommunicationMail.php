<?php

namespace App\Services;

use App\Models\{CommunicationMailAccount, Setting, User};
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\{Crypt, Schema};
use Illuminate\Validation\ValidationException;

class SharedCommunicationMail
{
    public const ADDRESS = 'app@sefaruniversal.eu';

    public function settings(): array
    {
        $smtp = (array) config('mail.mailers.smtp', []);
        $ownSmtp = strcasecmp((string) ($smtp['username'] ?? ''), self::ADDRESS) === 0;
        $settings = ['host' => $ownSmtp ? ($smtp['host'] ?? '') : '', 'port' => $ownSmtp ? (int) ($smtp['port'] ?? 587) : 587,
            'encryption' => $ownSmtp && (($smtp['encryption'] ?? '') === 'ssl' || (int) ($smtp['port'] ?? 0) === 465) ? 'ssl' : 'tls',
            'username' => self::ADDRESS, 'password' => $ownSmtp ? ($smtp['password'] ?? null) : null];
        // The central Google mailbox can use its existing app password for SMTP as well.
        if (!$ownSmtp) {
            $imap = app(CommunicationMailbox::class)->settings();
            if (strcasecmp((string) ($imap['username'] ?? ''), self::ADDRESS) === 0
                && in_array(strtolower((string) ($imap['host'] ?? '')), ['imap.gmail.com', 'imap.googlemail.com'], true)) {
                $settings['host'] = 'smtp.gmail.com';$settings['password'] = $imap['password'] ?? null;
            }
        }
        if (Schema::hasTable('settings')) {
            foreach (['host', 'port', 'encryption', 'username'] as $key) $settings[$key] = Setting::get('communications.shared_smtp_'.$key, $settings[$key]);
            $encrypted = Setting::get('communications.shared_smtp_password');
            if ($encrypted) {
                try { $settings['password'] = Crypt::decryptString($encrypted); }
                catch (\Throwable) { $settings['password'] = null; }
            }
        }
        $settings['port']=(int)$settings['port'];
        return $settings;
    }

    public function ready(): bool
    {
        if (!Schema::hasTable('settings') || (string) Setting::get('communications.shared_enabled', '1') !== '1') return false;
        $settings = $this->settings();
        $proof = (string) Setting::get('communications.shared_tested_fingerprint', '');
        return filled($settings['host']) && filled($settings['username']) && filled($settings['password']) && $proof !== ''
            && hash_equals($proof, $this->fingerprint($settings));
    }

    public function fingerprint(?array $settings = null): string
    {
        return hash('sha256', json_encode([self::ADDRESS, $settings ?? $this->settings()], JSON_THROW_ON_ERROR));
    }

    public function accountFor(User $actor, string $sender): ?CommunicationMailAccount
    {
        if ($sender === 'app') {
            abort_unless(app(CommunicationAccess::class)->administrator($actor), 403, 'El buzón compartido está disponible para administradores.');
            if (!$this->ready()) throw ValidationException::withMessages(['sender' => 'Configura y prueba el correo compartido app@sefaruniversal.eu antes de enviar.']);
            return null;
        }
        $account = CommunicationMailAccount::where('user_id', $actor->id)->first();
        if (!$account?->ready()) throw ValidationException::withMessages(['body' => 'Configura y prueba tu correo para enviar desde tu dirección.']);
        return $account;
    }

    public function mailer(bool $test = false)
    {
        $mailer = app(MailManager::class)->build(['transport' => 'app-mail', 'shared_mailbox' => true, 'is_test' => $test]);
        $mailer->alwaysFrom(self::ADDRESS, 'Sefar Universal');
        return $mailer;
    }

    public function transport()
    {
        $settings = $this->settings();
        $transport = app(MailManager::class)->build(['transport' => 'smtp', 'scheme' => $settings['encryption'] === 'ssl' ? 'smtps' : 'smtp',
            'host' => $settings['host'], 'port' => (int) $settings['port'], 'username' => $settings['username'], 'password' => $settings['password'],
            'timeout' => 30, 'require_tls' => true])->getSymfonyTransport();
        if (method_exists($transport, 'setRequireTls')) $transport->setRequireTls(true);
        return $transport;
    }
}
