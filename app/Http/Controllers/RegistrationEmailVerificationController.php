<?php

namespace App\Http\Controllers;

use App\Services\{PublicRegistrationGuard, RegistrationEmailVerification, RegistrationSecurity};
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RegistrationEmailVerificationController extends Controller
{
    public function send(Request $request, RegistrationEmailVerification $verification)
    {
        app(RegistrationSecurity::class)->start($request);
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254'], 'resend' => ['sometimes', 'boolean']]);
        app(PublicRegistrationGuard::class)->validate($request->only(['email', 'name', 'nombres', 'apellidos', 'registration_website']));
        try { $result = $verification->begin($request, $data['email'], $request->boolean('resend')); }
        catch (ValidationException $exception) { throw $exception; }
        catch (\Throwable) {
            return response()->json(['message' => 'No pudimos enviar el enlace de confirmación. Intenta de nuevo más tarde.'], 503)
                ->withHeaders(['Cache-Control' => 'private, no-store', 'Retry-After' => '60']);
        }
        if ($result['status'] === 'pending') {
            $context = $request->attributes->get(RegistrationSecurity::CONTEXT);
            $context['outcome'] = 'verification_sent';
            $request->attributes->set(RegistrationSecurity::CONTEXT, $context);
        }
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function status(Request $request, RegistrationEmailVerification $verification)
    {
        try { $result = $verification->status($request); }
        catch (\Throwable) { return response()->json(['message' => 'No pudimos comprobar la confirmación. Intenta de nuevo.'], 503)->header('Cache-Control', 'private, no-store'); }
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function confirm(string $token, RegistrationEmailVerification $verification)
    {
        try { $confirmed = $verification->confirm($token); }
        catch (\Throwable) { $confirmed = false; }
        return response()->view('auth.confirm-registration-email', compact('confirmed'), $confirmed ? 200 : 410)
            ->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
