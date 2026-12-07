<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class RecordEmployeeLogin
{
    public function handle(Login $event): void
    {
        if ($event->guard !== 'web' || ! ($event->user instanceof User) || ! $event->user->isInternalUser()) {
            return;
        }

        try {
            if (! Schema::hasTable('employee_login_events')) {
                return;
            }

            DB::table('employee_login_events')->insert([
                'user_id' => $event->user->getKey(),
                'logged_in_at' => now(),
            ]);
        } catch (Throwable) {
            Log::warning('Employee login event could not be recorded.');
        }
    }
}
