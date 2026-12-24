<?php

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ClientLoginRedirect
{
    public static function response(Request $request): ?RedirectResponse
    {
        if (! $request->user()?->hasRole('Cliente') || $request->wantsJson()) {
            return null;
        }

        // A previous payment/internal URL must not replace the client's COS landing page.
        $request->session()->forget('url.intended');

        return redirect()->route('clientes.status');
    }
}
