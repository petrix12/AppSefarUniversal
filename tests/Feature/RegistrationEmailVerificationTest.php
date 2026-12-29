<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Mail\ConfirmRegistrationEmail;
use App\Models\User;
use App\Services\{RegistrationEmailVerification, RegistrationSecurity};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Http, Mail, Queue, Route};
use Illuminate\Support\Str;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class RegistrationEmailVerificationTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'session.driver' => 'array', 'app.key' => 'base64:'.base64_encode(str_repeat('v', 32)), 'registration_security.blocked_ips' => [],
            'registration_security.paused' => false, 'registration_security.per_minute' => 60, 'registration_security.per_hour' => 1000,
            'registration_security.email_verification_required' => true, 'registration_security.turnstile.enabled' => true,
            'registration_security.turnstile.site_key' => 'confirmation-site', 'registration_security.turnstile.secret_key' => 'confirmation-private-secret',
            'registration_security.turnstile.hostnames' => ['sefar.test'],
            'logging.channels.registration_security' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]]);
        DB::purge('sqlite'); Cache::flush(); Mail::fake(); Queue::fake(); Http::preventStrayRequests();
        $this->withoutMiddleware(AuditRequests::class); $this->createRegistrationSchema();
        $this->artisan('migrate', ['--path' => ['database/migrations/2026_12_18_180000_create_registration_security_events.php',
            'database/migrations/2026_12_19_150000_create_pending_registrations_table.php']])->assertSuccessful();
        Http::fake(['challenges.cloudflare.com/*' => fn ($request) => Http::response(['success' => true, 'hostname' => 'sefar.test',
            'action' => str_starts_with($request['response'], 'email-') ? 'registration_email' : (str_starts_with($request['response'], 'login-') ? 'login' : 'register')])]);
        Route::middleware('web')->post('/__confirmed-registration', function (Request $request, RegistrationEmailVerification $verification) {
            $verification->requireVerified($request, $request->input('email'));
            $user = User::create(['name' => 'María García', 'email' => $request->input('email'), 'password' => 'not-a-real-password']);
            return response()->json(['id' => $user->id]);
        });
    }

    public function test_opening_registerv2_logs_out_and_rotates_the_authenticated_session(): void
    {
        config(['services.google.client_id' => null]);
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['url.intended' => '/dashboard', 'login.id' => $user->id,
            'login.remember' => true, '_old_input' => ['nombres' => 'María']]);
        $oldSession = session()->getId();
        $oldToken = session()->token();
        $this->get('/registerv2')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSessionMissing('url.intended')->assertSessionMissing('login.id')->assertSessionMissing('login.remember')
            ->assertSee("if (event.persisted) window.location.reload();", false);
        $this->assertGuest();
        $this->assertNotSame($oldSession, session()->getId());
        $this->assertNotSame($oldToken, session()->token());
        $this->get('/registerv2')->assertOk();
        $this->assertGuest();
    }

    public static function restrictedRegistrationVisitors(): array
    {
        return [
            'coordinator without contract' => ['Coord. de Nacionalidad y Genealogía', false],
            'blocked client' => ['Cliente', true],
        ];
    }

    #[DataProvider('restrictedRegistrationVisitors')]
    public function test_registration_logs_out_even_when_the_current_account_has_access_restrictions(string $role, bool $blocked): void
    {
        \Spatie\Permission\Models\Role::findOrCreate($role);
        $user = User::factory()->create(['contrato' => 0])->syncRoles($role);
        if ($blocked) {
            \Illuminate\Support\Facades\Schema::create('user_access_blocks', function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->id(); $table->unsignedBigInteger('user_id'); $table->string('reason')->nullable();
            });
            DB::table('user_access_blocks')->insert(['user_id' => $user->id, 'reason' => 'retired']);
        }
        $this->actingAs($user)->get('/registerv2')->assertOk()->assertSee('registerV2Form');
        $this->assertGuest();
        $this->assertTrue($user->fresh()->hasRole($role));
        $this->assertSame($blocked, $user->fresh()->hasIndividualClientBlock());
    }

    public function test_logout_preserves_confirmed_email_google_progress_and_validation_errors(): void
    {
        $this->sendLink()->assertOk();
        $this->get($this->link())->assertOk();
        $proof = session(RegistrationEmailVerification::SESSION);
        $google = ['email' => 'person@gmail.com', 'subject' => 'google-fixture', 'nombres' => 'Persona',
            'apellidos' => 'Ficticia', 'authoritative_email' => true, 'expires_at' => now()->addMinutes(10)->timestamp];
        $errors = new \Illuminate\Support\ViewErrorBag;
        $errors->put('default', new \Illuminate\Support\MessageBag(['passport' => 'Revisa tu documento.']));
        $user = User::factory()->create();
        $this->actingAs($user)->withSession([
            \App\Services\GoogleAuthenticationService::REGISTRATION => $google,
            '_old_input' => ['nombres' => 'María'], 'errors' => $errors,
        ])->get('/registerv2')->assertOk()->assertSessionHasErrors('passport')
            ->assertSessionHasInput('nombres', 'María')->assertSee('Google verificado');
        $this->assertGuest();
        $this->assertSame($proof, session(RegistrationEmailVerification::SESSION));
        $this->assertSame($google, session(\App\Services\GoogleAuthenticationService::REGISTRATION));
        $this->getJson(route('registration-email.status'))->assertOk()->assertJsonPath('status', 'ready');
    }

    public function test_remembered_login_cannot_reauthenticate_after_opening_registration(): void
    {
        $user = User::factory()->create()->syncRoles('Cliente');
        $login = $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => true,
            'cf-turnstile-response' => 'login-'.Str::uuid()])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $guard = \Illuminate\Support\Facades\Auth::guard('web');
        $cookieName = $guard->getRecallerName();
        $cookieValue = $login->getCookie($cookieName)->getValue();
        $rememberToken = $user->fresh()->getRememberToken();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->withCookie($cookieName, $cookieValue)->get('/registerv2')->assertOk()->assertCookieExpired($cookieName);
        $this->assertGuest();
        $this->assertNotSame($rememberToken, $user->fresh()->getRememberToken());
        \Illuminate\Support\Facades\Auth::forgetGuards();
        Route::middleware(['web', 'auth'])->get('/__registration-protected', fn () => response('private'));
        $this->get('/__registration-protected')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_opening_registration_cancels_an_unfinished_two_factor_login(): void
    {
        $this->withSession(['login.id' => 123, 'login.remember' => true, 'password_hash_web' => 'previous-login',
            'auth.password_confirmed_at' => now()->timestamp, 'url.intended' => '/dashboard']);
        $previousId = session()->getId();
        $this->get('/registerv2')->assertOk()->assertSessionMissing('login.id')->assertSessionMissing('login.remember')
            ->assertSessionMissing('password_hash_web')->assertSessionMissing('auth.password_confirmed_at')
            ->assertSessionMissing('url.intended');
        $this->assertGuest();
        $this->assertNotSame($previousId, session()->getId());
    }

    public function test_registration_renders_a_working_csrf_token_after_logout_and_rejects_the_old_token(): void
    {
        $this->app->bind(\App\Http\Middleware\VerifyCsrfToken::class, fn ($app) =>
            new class($app, $app['encrypter']) extends \App\Http\Middleware\VerifyCsrfToken {
                protected function runningUnitTests() { return false; }
            });
        Route::middleware('web')->post('/__registration-csrf', fn () => response('accepted'));
        $user = User::factory()->create();
        $oldToken = Str::random(40);
        $html = $this->actingAs($user)->withSession(['_token' => $oldToken])->get('/registerv2')->assertOk()->getContent();
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $token = (new \DOMXPath($document))->query('//form[@id="registerV2Form"]//input[@name="_token"]')->item(0)->getAttribute('value');
        $this->assertNotSame($oldToken, $token);
        $this->post('/__registration-csrf', ['_token' => $oldToken])->assertStatus(419);
        $this->post('/__registration-csrf', ['_token' => $token])->assertOk();
    }

    public function test_the_registration_logout_does_not_sign_out_other_routes_or_prevent_a_later_login(): void
    {
        Route::middleware(['web', 'auth'])->get('/__logout-scope', fn () => response('private'));
        $previous = User::factory()->create();
        $next = User::factory()->create();
        $this->actingAs($previous)->get('/__logout-scope?next=/registerv2')->assertOk();
        $this->assertAuthenticatedAs($previous);
        $this->get('/registerv2')->assertOk()->assertSessionMissing('password_hash_web');
        $this->assertGuest();
        $this->post('/login', ['email' => $next->email, 'password' => 'password',
            'cf-turnstile-response' => 'login-'.Str::uuid()])->assertRedirect();
        $this->get('/__logout-scope')->assertOk();
        $this->assertAuthenticatedAs($next);
    }

    private function sendLink(string $email = 'maria@correo.invalid', bool $resend = false)
    {
        return $this->postJson(route('registration-email.send'), ['email' => $email, 'nombres' => 'María', 'apellidos' => 'García',
            'resend' => $resend, 'cf-turnstile-response' => 'email-'.Str::uuid()]);
    }

    private function link(): string { return Mail::sent(ConfirmRegistrationEmail::class)->last()->confirmationUrl; }

    public function test_registerv2_has_one_action_that_validates_the_form_and_continues_after_confirmation(): void
    {
        config(['services.google.client_id' => null]);
        $html = $this->get('/registerv2')->assertOk()
            ->assertSee('data-auto-submit="true"', false)
            ->assertSee('Enviar enlace de verificación de correo')
            ->assertDontSee('Confirma tu correo si es tu primer registro')
            ->assertDontSee('Completa tus datos y confirma el enlace')
            ->assertSee('data-email-wait hidden', false)
            ->assertSee('<strong>sin cerrar esta ventana</strong>', false)
            ->assertDontSee('¡Registrarme ahora!')->getContent();
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $actions = (new \DOMXPath($document))->query('//form[@id="registerV2Form"]//button');
        $this->assertCount(1, $actions);
        $this->assertSame('submit', $actions->item(0)->getAttribute('type'));
    }

    public function test_link_confirmation_precedes_account_creation_and_is_consumed_only_after_creation(): void
    {
        $this->sendLink()->assertOk()->assertJsonPath('status', 'pending');
        $this->assertDatabaseCount('pending_registrations', 1);
        $raw = DB::table('pending_registrations')->sole();
        $this->assertNotSame('maria@correo.invalid', $raw->email);
        $this->assertSame(hash('sha256', basename(parse_url($this->link(), PHP_URL_PATH))), $raw->token_hash);
        foreach (['users', 'agclientes', 'compras', 'facturas'] as $table) $this->assertDatabaseCount($table, 0);
        Mail::assertSentCount(1); Mail::assertSent(ConfirmRegistrationEmail::class);
        $this->postJson('/__confirmed-registration', ['email' => 'maria@correo.invalid'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->get($this->link())->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('Tu correo está confirmado');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('pending_registrations', 1);
        $this->getJson(route('registration-email.status'))->assertOk()->assertJsonPath('status', 'ready');
        $this->postJson('/__confirmed-registration', ['email' => 'maria@correo.invalid'])->assertOk();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('pending_registrations', 0);
        $this->getJson(route('registration-email.status'))->assertJsonPath('status', 'none');
        Mail::assertSentCount(1);
    }

    public function test_direct_registerv2_post_cannot_create_accounts_without_email_confirmation(): void
    {
        $this->postJson('/registerv2', ['name' => 'María García', 'nombres' => 'María', 'apellidos' => 'García', 'email' => 'maria@correo.invalid',
            'cf-turnstile-response' => 'register-'.Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('email');
        foreach (['users', 'agclientes', 'compras', 'facturas'] as $table) $this->assertDatabaseCount($table, 0);
        Mail::assertNothingOutgoing();
    }

    public function test_expired_abandoned_pending_rows_are_pruned_without_creating_users_or_sending_reminders(): void
    {
        $this->sendLink()->assertOk();
        $this->travel(RegistrationEmailVerification::LIFETIME + 1)->seconds();
        $this->artisan('registrations:prune-pending')->assertSuccessful();
        $this->assertDatabaseCount('pending_registrations', 0);
        foreach (['users', 'agclientes', 'compras', 'facturas'] as $table) $this->assertDatabaseCount($table, 0);
        Mail::assertSentCount(1); Queue::assertNothingPushed(); $this->travelBack();
    }

    public function test_confirmation_does_not_authorize_another_email_or_session(): void
    {
        $this->sendLink()->assertOk(); $this->get($this->link())->assertOk();
        $this->postJson('/__confirmed-registration', ['email' => 'otra@correo.invalid'])->assertUnprocessable();
        $pending = session(RegistrationEmailVerification::SESSION.'.pending');
        $this->withSession([RegistrationEmailVerification::SESSION => ['nonce' => 'another-browser', 'pending' => $pending]])
            ->postJson('/__confirmed-registration', ['email' => 'maria@correo.invalid'])->assertUnprocessable();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_expired_or_invalid_links_create_no_account(): void
    {
        $this->sendLink()->assertOk(); $link = $this->link(); $this->travel(RegistrationEmailVerification::LIFETIME + 1)->seconds();
        $this->get($link)->assertStatus(410)->assertSee('Este enlace ya no está disponible');
        $this->get(route('registration-email.confirm', str_repeat('a', 64)))->assertStatus(410);
        $this->postJson('/__confirmed-registration', ['email' => 'maria@correo.invalid'])->assertUnprocessable();
        $this->assertDatabaseCount('users', 0); $this->travelBack();
    }

    public function test_existing_accounts_including_unverified_legacy_emails_receive_no_confirmation_and_can_login(): void
    {
        $user = User::factory()->create(['email' => 'maria@correo.invalid', 'email_verified_at' => null])->syncRoles('Cliente');
        $this->sendLink()->assertOk()->assertJsonPath('status', 'ready'); Mail::assertNothingOutgoing();
        $this->get('/login')->assertOk()->assertDontSee('data-registration-email', false);
        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'cf-turnstile-response' => 'login-'.Str::uuid()])->assertRedirect();
        $this->assertAuthenticatedAs($user); Mail::assertNothingOutgoing();
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_sending_link_requires_the_correct_captcha_and_accepts_no_empty_or_reused_token(): void
    {
        $this->postJson(route('registration-email.send'), ['email' => 'maria@correo.invalid'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
        $this->postJson(route('registration-email.send'), ['email' => 'maria@correo.invalid', 'cf-turnstile-response' => 'register-wrong-action'])->assertUnprocessable();
        $token = 'email-single-use';
        $this->postJson(route('registration-email.send'), ['email' => 'maria@correo.invalid', 'cf-turnstile-response' => $token])->assertOk();
        $this->travel(61)->seconds();
        $this->postJson(route('registration-email.send'), ['email' => 'maria@correo.invalid', 'resend' => true, 'cf-turnstile-response' => $token])->assertUnprocessable();
        Mail::assertSentCount(1); $this->assertDatabaseCount('users', 0); $this->travelBack();
    }

    public function test_resending_expires_the_old_link_and_limits_delivery_attempts_per_address(): void
    {
        $this->sendLink()->assertOk(); $old = $this->link();
        $this->sendLink(resend: true)->assertUnprocessable(); Mail::assertSentCount(1);
        $this->travel(61)->seconds(); $this->sendLink(resend: true)->assertOk(); $this->get($old)->assertStatus(410);
        $this->travel(61)->seconds(); $this->sendLink(resend: true)->assertOk();
        $this->travel(61)->seconds(); $this->sendLink(resend: true)->assertUnprocessable();
        Mail::assertSentCount(3); $this->assertDatabaseCount('users', 0); $this->travelBack();
    }

    public function test_test_and_internal_emails_and_filled_honeypots_receive_no_confirmation(): void
    {
        foreach (['qa@ex.com', 'test123@gmail.com', 'nombre@sefaruniversal.eu'] as $email) $this->sendLink($email)->assertUnprocessable();
        $this->travel(61)->seconds();
        $this->postJson(route('registration-email.send'), ['email' => 'maria@correo.invalid', 'registration_website' => 'bot',
            'cf-turnstile-response' => 'email-'.Str::uuid()])->assertUnprocessable();
        Mail::assertNothingOutgoing(); $this->assertDatabaseCount('users', 0); $this->travelBack();
    }

    public function test_email_template_has_a_branded_button_text_version_and_no_numeric_challenge(): void
    {
        $mail = new ConfirmRegistrationEmail('https://sefar.test/registro/confirmar/'.str_repeat('a', 64), 20);
        $html = $mail->render();
        $this->assertStringContainsString('Confirmar mi correo', $html);
        $this->assertStringContainsString('sefar-email', $html);
        $this->assertStringContainsString('20 minutos', $html);
        $this->assertStringNotContainsString('código de verificación', $html);
        if ($folder = getenv('SEFAR_CONFIRMATION_PREVIEW_DIR')) {
            file_put_contents($folder.'/email.html', $html);
            file_put_contents($folder.'/register.html', $this->get('/registerv2')->assertOk()->assertSee('data-registration-email', false)->getContent());
        }
    }

    public function test_existing_staff_with_internal_email_can_login_without_confirmation(): void
    {
        \Spatie\Permission\Models\Role::findOrCreate('Administrador');
        $user = User::factory()->create(['email' => 'asesor@sefaruniversal.eu', 'email_verified_at' => null])->syncRoles('Administrador');
        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'cf-turnstile-response' => 'login-'.Str::uuid()])->assertRedirect();
        $this->assertAuthenticatedAs($user); $this->assertDatabaseCount('pending_registrations', 0); Mail::assertNothingOutgoing();
    }

    public function test_mail_failure_removes_the_pending_row_without_creating_a_user_or_exposing_transport_details(): void
    {
        $pendingMail = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $pendingMail->shouldReceive('send')->once()->andThrow(new \Symfony\Component\Mailer\Exception\TransportException('never-expose-transport-details'));
        Mail::shouldReceive('to')->once()->with('maria@correo.invalid')->andReturn($pendingMail);
        $this->sendLink()->assertStatus(503)->assertDontSee('never-expose-transport-details');
        $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('pending_registrations', 0);
    }

    public function test_even_confirmed_pending_rows_are_removed_if_the_registration_is_abandoned_and_live_rows_survive(): void
    {
        $this->sendLink()->assertOk(); $this->get($this->link())->assertOk();
        $this->assertNotNull(\App\Models\PendingRegistration::sole()->verified_at);
        $this->travel(RegistrationEmailVerification::LIFETIME + 1)->seconds();
        $live = \App\Models\PendingRegistration::create(['email' => 'live@correo.invalid', 'email_hash' => hash('sha256', 'live@correo.invalid'),
            'token_hash' => str_repeat('b', 64), 'session_hash' => str_repeat('c', 64), 'expires_at' => now()->addMinutes(20)]);
        $this->artisan('registrations:prune-pending')->assertSuccessful();
        $this->assertDatabaseCount('pending_registrations', 1); $this->assertSame($live->id, \App\Models\PendingRegistration::sole()->id);
        $this->assertDatabaseCount('users', 0); Mail::assertSentCount(1); $this->travelBack();
    }

    public function test_a_rolled_back_registration_keeps_the_confirmation_available_for_retry(): void
    {
        $this->sendLink()->assertOk(); $this->get($this->link())->assertOk();
        Route::middleware('web')->post('/__rolled-back-registration', function (Request $request, RegistrationEmailVerification $verification) {
            $verification->requireVerified($request, $request->input('email'));
            DB::beginTransaction();
            User::create(['name' => 'María García', 'email' => $request->input('email'), 'password' => 'not-a-real-password']);
            DB::rollBack();
            return response()->json(['rolled_back' => true]);
        });
        $this->postJson('/__rolled-back-registration', ['email' => 'maria@correo.invalid'])->assertOk();
        $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('pending_registrations', 1);
        $this->postJson('/__confirmed-registration', ['email' => 'maria@correo.invalid'])->assertOk();
        $this->assertDatabaseCount('users', 1); $this->assertDatabaseCount('pending_registrations', 0);
    }

    public static function alternateCreators(): array
    {
        return [[\App\Actions\Fortify\CreateNewUser::class, 'create'], [\App\Http\Controllers\Auth\RegisteredUserController::class, 'store'],
            [\App\Http\Controllers\ProveedorRegisterController::class, 'store']];
    }

    #[DataProvider('alternateCreators')]
    public function test_alternate_public_creation_actions_also_require_confirmation_before_any_write(string $class, string $method): void
    {
        $input = ['email' => 'maria@correo.invalid', 'name' => 'María García', 'nombres' => 'María', 'apellidos' => 'García'];
        try {
            app($class)->{$method}($method === 'create' ? $input : Request::create('/register', 'POST', $input));
            $this->fail('The action created an account before confirming the address.');
        } catch (\Illuminate\Validation\ValidationException $exception) { $this->assertArrayHasKey('email', $exception->errors()); }
        foreach (['users', 'agclientes', 'compras', 'facturas', 'pending_registrations'] as $table) $this->assertDatabaseCount($table, 0);
        Mail::assertNothingOutgoing();
    }
}
