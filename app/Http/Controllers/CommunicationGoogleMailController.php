<?php

namespace App\Http\Controllers;

use App\Models\CommunicationMailAccount;
use App\Services\GoogleMailAccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommunicationGoogleMailController extends Controller
{
    public function redirect(Request $request, GoogleMailAccountService $google): RedirectResponse
    {
        abort_unless($google->configured(), 503, 'La conexión de correo con Google no está configurada.');
        $state = Str::random(64);
        $request->session()->put('communication_google_mail_oauth', [
            'state' => hash('sha256', $state), 'user_id' => $request->user()->id,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->away($google->authorizationUrl($state));
    }

    public function callback(Request $request, GoogleMailAccountService $google): RedirectResponse
    {
        $flow = $request->session()->pull('communication_google_mail_oauth');
        if (! is_array($flow) || (int) ($flow['user_id'] ?? 0) !== (int) $request->user()->id
            || (int) ($flow['expires_at'] ?? 0) <= now()->timestamp
            || ! is_string($flow['state'] ?? null) || ! hash_equals($flow['state'], hash('sha256', (string) $request->query('state')))) {
            return redirect()->route('communications.settings')->withErrors(['google' => 'La autorización de Google venció. Inicia la conexión de nuevo.']);
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('communications.settings')->withErrors(['google' => 'No se completó la autorización de Google.']);
        }

        try {
            $credentials = $google->exchangeAuthorizationCode((string) $request->query('code'));
            $identity = $google->verifiedIdentity($credentials);
            $user = $request->user();
            if (strcasecmp($identity['email'], (string) $user->email) !== 0 || empty($credentials['refresh_token'])) {
                throw ValidationException::withMessages(['google' => 'Conecta la cuenta de Google que coincide con tu correo y concede acceso sin conexión.']);
            }

            $account = CommunicationMailAccount::firstOrNew(['user_id' => $user->id]);
            $account->email = $user->email;
            $account->display_name = $account->display_name ?: $user->name;
            $account->google_refresh_token = $credentials['refresh_token'];
            $account->enabled = true;
            $account->tested_at = now();
            $account->save();
            $account->refresh();
            $account->tested_fingerprint = $account->fingerprint();
            $account->save();

            return redirect()->route('communications.settings')->with('success', 'Google quedó conectado. Los mensajes saldrán desde '.$user->email.'.');
        } catch (ValidationException $exception) {
            return redirect()->route('communications.settings')->withErrors(['google' => $exception->errors()['google'][0] ?? 'No se pudo verificar la cuenta de Google.']);
        } catch (\Throwable) {
            return redirect()->route('communications.settings')->withErrors(['google' => 'No se pudo conectar Google. Revisa la configuración OAuth e inténtalo de nuevo.']);
        }
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $account = CommunicationMailAccount::where('user_id', $request->user()->id)->first();
        if ($account) {
            $account->google_refresh_token = null;
            $account->enabled = false;
            $account->tested_at = null;
            $account->tested_fingerprint = null;
            $account->save();
        }

        return back()->with('success', 'La conexión de Google se desconectó.');
    }
}
