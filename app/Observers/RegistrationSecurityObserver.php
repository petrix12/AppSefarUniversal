<?php

namespace App\Observers;

use App\Models\User;
use App\Services\RegistrationSecurity;

class RegistrationSecurityObserver
{
    public function created(User $user): void
    {
        app(RegistrationSecurity::class)->userCreated($user);
        app(\App\Services\RegistrationEmailVerification::class)->created($user);
    }
}
