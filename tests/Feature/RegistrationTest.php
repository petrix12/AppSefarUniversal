<?php

namespace Tests\Feature;

use App\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Jetstream;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_disabled_legacy_registration_screen_is_not_available()
    {
        $response = $this->get('/register');

        $response->assertNotFound();
    }

    public function test_the_disabled_legacy_endpoint_cannot_create_an_account()
    {
        $response = $this->post('/register', [
            'name' => 'María García',
            'email' => 'maria@correo.invalid',
            'password' => 'password',
            'password_confirmation' => 'password',
            'terms' => Jetstream::hasTermsAndPrivacyPolicyFeature(),
        ]);

        $response->assertNotFound();
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }
}
