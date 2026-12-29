<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Jetstream\Http\Livewire\LogoutOtherBrowserSessionsForm;
use Livewire\Livewire;
use Tests\TestCase;

class BrowserSessionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // This Jetstream action intentionally does nothing for the array driver.
        // Exercise it against the isolated SQLite sessions table instead.
        config(['session.driver' => 'database', 'session.connection' => 'sqlite']);
        $this->app->instance('session.store', $this->app['session']->driver('database'));
        // Livewire's component test requests bypass the web middleware stack.
        $this->app['events']->listen(\Illuminate\Routing\Events\RouteMatched::class,
            fn ($event) => $event->request->setLaravelSession($this->app['session.store']));
    }

    public function test_other_browser_sessions_can_be_logged_out(): void
    {
        $this->actingAs($user = User::factory()->create());
        $otherUser = User::factory()->create();
        $currentId = session()->getId();
        $this->sessionRecord($currentId, $user->id);
        $this->sessionRecord('other-browser', $user->id);
        $this->sessionRecord('another-user-browser', $otherUser->id);

        Livewire::test(LogoutOtherBrowserSessionsForm::class)
            ->set('password', 'password')
            ->call('logoutOtherBrowserSessions')
            ->assertHasNoErrors()
            ->assertDispatched('loggedOut');

        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser']);
        $this->assertDatabaseHas('sessions', ['id' => $currentId, 'user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'another-user-browser', 'user_id' => $otherUser->id]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_incorrect_password_cannot_close_other_sessions(): void
    {
        $this->actingAs($user = User::factory()->create());
        $this->sessionRecord('other-browser', $user->id);

        Livewire::test(LogoutOtherBrowserSessionsForm::class)
            ->set('password', 'wrong-password')
            ->call('logoutOtherBrowserSessions')
            ->assertHasErrors(['password'])
            ->assertNotDispatched('loggedOut');

        $this->assertDatabaseHas('sessions', ['id' => 'other-browser', 'user_id' => $user->id]);
        $this->assertAuthenticatedAs($user);
    }

    private function sessionRecord(string $id, int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $userId, 'ip_address' => '127.0.0.1',
            'user_agent' => 'Local test browser', 'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ]);
    }
}
