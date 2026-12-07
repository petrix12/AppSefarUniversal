<?php

namespace App\Providers;

use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use JeroenNoten\LaravelAdminLte\Events\BuildingMenu;
use JeroenNoten\LaravelAdminLte\Events\DarkModeWasToggled;
use JeroenNoten\LaravelAdminLte\Events\ReadingDarkModePreference;
use Illuminate\Support\Facades\Auth;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array
     */
    protected $listen = [
        \Illuminate\Auth\Events\Login::class => [
            \App\Listeners\CompleteGoogleAccountLink::class,
            \App\Listeners\RecordEmployeeLogin::class,
        ],
        \Illuminate\Mail\Events\MessageSending::class => [
            \App\Listeners\PreventBlockedClientDelivery::class.'@mail',
            \App\Listeners\ApplyAppEmailTemplate::class,
        ],
        \Illuminate\Notifications\Events\NotificationSending::class => [\App\Listeners\PreventBlockedClientDelivery::class.'@notification'],
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        //
        Event::listen(
            ReadingDarkModePreference::class,
            [$this, 'handleReadingDarkModeEvt']
        );

        // Register listener for DarkModeWasToggled AdminLTE event.

        Event::listen(
            DarkModeWasToggled::class,
            [$this, 'handleDarkModeWasToggledEvt']
        );
    }
    public function handleReadingDarkModeEvt(ReadingDarkModePreference $event)
    {
        $user = Auth::user();
        if ($user === null) {
            return;
        }

        $darkModeCfg = $user->dark_mode;

        // Setup initial dark mode preference.

        if ($darkModeCfg == true || $darkModeCfg == 1 || $darkModeCfg == "1") {
            $event->darkMode->enable();
        } else {
            $event->darkMode->disable();
        }
    }

    /**
     * Handle the DarkModeWasToggled AdminLTE event.
     *
     * @param DarkModeWasToggled $event
     * @return void
     */
    public function handleDarkModeWasToggledEvt(DarkModeWasToggled $event)
    {
        $user = Auth::user();
        if ($user === null) {
            return;
        }

        $darkModeCfg = $event->darkMode->isEnabled();

        if ($darkModeCfg) {
            $updatedb = 1;
        } else {
            $updatedb = 0;
        }

        $user->update(['dark_mode' => $updatedb]);
    }
}
