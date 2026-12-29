<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LogoutForRegisterV2
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->routeIs('register.v2.form')) {
            $guard = Auth::guard('web');
            $authenticated = $guard->check();
            if ($authenticated) {
                $guard->logout();
            }

            if ($authenticated || $request->session()->has('login.id')) {
                // Preserve registration/verification progress while destroying the old session ID.
                $request->session()->regenerate(true);
            }
            $request->session()->forget([
                'url.intended', 'login.id', 'login.remember',
                'password_hash_web', 'auth.password_confirmed_at',
            ]);
        }

        return $next($request);
    }
}
