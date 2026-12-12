<?php

namespace App\Services;

use App\Models\CommunicationMailAccount;
use Google\Client;
use Google\Service\Gmail;
use Symfony\Component\Mime\Email;

class GoogleMailAccountService
{
    public function configured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'))
            && filled(config('services.google.mail_redirect'));
    }

    public function client(): Client
    {
        $client = new Client();
        $client->setClientId((string) config('services.google.client_id'));
        $client->setClientSecret((string) config('services.google.client_secret'));
        $client->setRedirectUri((string) config('services.google.mail_redirect'));
        $client->setScopes(['openid', 'email', 'https://www.googleapis.com/auth/gmail.send']);
        $client->setAccessType('offline');
        $client->setPrompt('consent select_account');

        return $client;
    }

    public function authorizationUrl(string $state): string
    {
        $client = $this->client();
        $client->setState($state);

        return $client->createAuthUrl();
    }

    public function exchangeAuthorizationCode(string $code): array
    {
        $credentials = $this->client()->fetchAccessTokenWithAuthCode($code);
        $scopes = preg_split('/\s+/', (string) ($credentials['scope'] ?? '')) ?: [];
        if (isset($credentials['error']) || empty($credentials['access_token'])
            || ! in_array('https://www.googleapis.com/auth/gmail.send', $scopes, true)) {
            throw new \RuntimeException('Google OAuth token exchange failed.');
        }

        return $credentials;
    }

    public function verifiedIdentity(array $credentials): array
    {
        $identity = $this->client()->verifyIdToken($credentials['id_token'] ?? null);
        $email = strtolower(trim((string) ($identity['email'] ?? '')));
        if (! is_array($identity) || ! filter_var($identity['email_verified'] ?? null, FILTER_VALIDATE_BOOLEAN)
            || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('Google did not return a verified email identity.');
        }

        return ['email' => $email];
    }

    public function send(CommunicationMailAccount $account, Email $email): string
    {
        if (! filled($account->google_refresh_token)) throw new \RuntimeException('Google account is not connected.');
        $client = $this->client();
        $token = $client->fetchAccessTokenWithRefreshToken($account->google_refresh_token);
        if (isset($token['error']) || empty($token['access_token'])) throw new \RuntimeException('Google access token refresh failed.');
        $gmail = new Gmail($client);
        $message = new Gmail\Message();
        $message->setRaw(rtrim(strtr(base64_encode($email->toString()), '+/', '-_'), '='));
        $sent = $gmail->users_messages->send('me', $message);

        return (string) $sent->getId();
    }
}
