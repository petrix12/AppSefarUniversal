<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\{RegistrationSecurityEvent, Setting, User};
use App\Services\{RegistrationCaptcha, RegistrationSecurity};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Crypt, DB, Gate, Http, Log, Mail, Queue, Route, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationSecurityTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'session.driver' => 'array', 'logging.channels.registration_security' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class],
            'registration_security.blocked_ips' => ['68.164.180.177'], 'registration_security.paused' => false,
            'registration_security.per_minute' => 2, 'registration_security.per_hour' => 3,
            'app.key' => 'base64:'.base64_encode(str_repeat('g', 32)), 'registration_security.turnstile.enabled' => false]);
        DB::purge('sqlite');
        Cache::flush();
        Mail::fake(); Queue::fake(); Http::preventStrayRequests();
        $this->withoutMiddleware(AuditRequests::class);
        $this->createRegistrationSchema();
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_18_180000_create_registration_security_events.php'])->assertSuccessful();
        foreach (['register', 'registerv2', 'registro-coordinador'] as $path) Route::middleware('web')->post('/'.$path, function (Request $request) {
            $user = User::create(['name' => 'Persona de prueba', 'email' => 'fixture-'.User::count().'@example.test', 'password' => 'test', 'servicio' => 'Servicio validado']);
            return response()->json(['id' => $user->id]);
        });
        Route::get('/__registration-health', fn () => response('OK'));
        Route::post('/__unrelated-payment', fn () => response('OK'));
    }

    public function test_reported_ip_is_rejected_before_registration_login_or_other_application_actions(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '68.164.180.177']);
        $this->get('/__registration-health')->assertForbidden()->assertHeader('X-Sefar-Protection', 'blocked_ip');
        $this->postJson('/registerv2', ['servicio' => ['malformed'], 'password' => 'never-log-this'])->assertForbidden();
        $this->postJson('/login')->assertForbidden();
        $this->assertDatabaseCount('users', 0);
        $event = RegistrationSecurityEvent::sole();
        $this->assertSame('68.164.180.177', $event->ip_address);
        $this->assertSame('blocked_ip', $event->outcome);
        $this->assertTrue($event->sampled);
        $this->assertStringNotContainsString('never-log-this', json_encode($event->getAttributes()));
        Mail::assertNothingSent(); Http::assertNothingSent();
    }

    public function test_untrusted_forwarded_headers_cannot_evade_a_ban_or_ban_an_innocent_visitor(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '68.164.180.177'])
            ->withHeader('X-Forwarded-For', '135.136.5.18')->get('/__registration-health')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '135.136.5.18'])
            ->withHeader('X-Forwarded-For', '68.164.180.177')->get('/__registration-health')->assertOk();
    }

    public function test_global_ip_blocks_do_not_store_private_quote_capabilities_from_the_requested_path(): void
    {
        $token = str_repeat('a', 64);
        $this->withServerVariables(['REMOTE_ADDR' => '68.164.180.177'])->get('/presupuesto/'.$token)->assertForbidden();
        $event = RegistrationSecurityEvent::sole();
        $this->assertSame('/presupuesto/[oculto]', $event->path);
        $this->assertStringNotContainsString($token, $event->toJson());
    }

    public function test_ip_limit_is_shared_across_services_emails_and_registration_endpoints(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10']);
        $this->postJson('/registerv2', ['email' => 'first@example.test', 'servicio' => 'Análisis por semana'])->assertOk();
        $this->postJson('/registro-coordinador', ['email' => 'second@example.test'])->assertOk();
        $this->postJson('/register', ['email' => 'third@example.test', 'servicio' => 'Española LMD'])
            ->assertStatus(429)->assertHeader('Retry-After')->assertHeader('X-Sefar-Protection', 'throttled');
        $this->assertDatabaseCount('users', 2);
        $this->assertSame(2, RegistrationSecurityEvent::where('outcome', 'created')->count());
        $this->assertSame(1, RegistrationSecurityEvent::where('outcome', 'throttled')->count());
        $this->postJson('/__unrelated-payment')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])->postJson('/registerv2')->assertOk();
    }

    public function test_hourly_limit_survives_the_minute_window_and_then_expires(): void
    {
        $this->postJson('/registerv2')->assertOk(); $this->postJson('/registerv2')->assertOk();
        $this->postJson('/registerv2')->assertStatus(429);
        $this->travel(61)->seconds();
        $this->postJson('/registerv2')->assertOk();
        $response = $this->postJson('/registerv2')->assertStatus(429);
        $this->assertGreaterThan(60, (int) $response->headers->get('Retry-After'));
        $this->travel(3601)->seconds();
        $this->postJson('/registerv2')->assertOk();
        $this->travelBack();
    }

    #[DataProvider('registrationPaths')]
    public function test_emergency_pause_stops_only_registration_submissions(string $path): void
    {
        config(['registration_security.paused' => true]);
        $this->postJson($path)->assertStatus(503)->assertHeader('Retry-After', '300')->assertHeader('X-Sefar-Protection', 'paused');
        $this->get('/__registration-health')->assertOk();
        $this->post('/__unrelated-payment')->assertOk();
        $this->assertDatabaseCount('users', 0);
        $this->assertSame('paused', RegistrationSecurityEvent::sole()->outcome);
    }

    public static function registrationPaths(): array { return [['/register'], ['/registerv2'], ['/registro-coordinador']]; }

    public function test_protections_work_before_the_monitoring_migration_is_applied(): void
    {
        Schema::drop('registration_security_events');
        $this->withServerVariables(['REMOTE_ADDR' => '68.164.180.177'])->postJson('/registerv2')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20']);
        $this->postJson('/registerv2')->assertOk(); $this->postJson('/registerv2')->assertOk();
        $this->postJson('/registerv2')->assertStatus(429);
    }

    public function test_monitoring_links_the_created_user_and_stores_no_credentials_or_query_tokens(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.30'])
            ->withHeaders(['User-Agent' => 'Browser fixture', 'Referer' => 'https://sefaruniversal.com/landing-registro/?secret=never-store-referrer'])
            ->postJson('/registerv2', ['servicio' => 'Española LMD', 'password' => 'never-store-password', 'token' => 'never-store-token'])->assertOk();
        $event = RegistrationSecurityEvent::sole();
        $this->assertSame(User::sole()->id, $event->user_id);
        $this->assertSame('created', $event->outcome);
        $this->assertSame('Servicio validado', $event->service);
        $this->assertSame('/registerv2', $event->path);
        $this->assertSame('198.51.100.30', $event->peer_ip);
        $this->assertFalse($event->trusted_proxy);
        $this->assertSame('sefaruniversal.com/landing-registro/', $event->referrer);
        $json = json_encode($event->getAttributes());
        foreach (['never-store-referrer', 'never-store-password', 'never-store-token', 'fixture-0@example.test'] as $secret) $this->assertStringNotContainsString($secret, $json);
    }

    private function settingsSchema(): void
    {
        if (!Schema::hasTable('settings')) $this->artisan('migrate', ['--path' => 'database/migrations/2026_05_07_100000_create_settings_table.php'])->assertSuccessful();
        \Spatie\Permission\Models\Role::findOrCreate('Administrador');
        \Spatie\Permission\Models\Role::findOrCreate('Ventas');
    }

    private function enableCaptcha(): void
    {
        $this->settingsSchema();
        $settings = ['site_key' => 'test-site-key', 'secret_key' => 'private-fixture-secret', 'hostnames' => ['sefar.test']];
        Setting::set('security.turnstile.site_key', $settings['site_key']);
        Setting::set('security.turnstile.secret_key', Crypt::encryptString($settings['secret_key']));
        Setting::set('security.turnstile.hostnames', json_encode($settings['hostnames']));
        Setting::set('security.turnstile.enabled', '1');
        Setting::set('security.turnstile.fingerprint', app(RegistrationCaptcha::class)->fingerprint($settings));
    }

    private function captchaResponse(array $changes = []): array
    {
        return array_replace(['success' => true, 'hostname' => 'sefar.test', 'action' => 'register'], $changes);
    }

    public function test_registration_and_login_cannot_bypass_captcha_with_missing_or_malformed_tokens(): void
    {
        $this->enableCaptcha();
        $this->postJson('/registerv2')->assertStatus(422)->assertJsonValidationErrors('captcha');
        $this->postJson('/login', ['cf-turnstile-response' => ['invalid']])->assertStatus(422)->assertJsonValidationErrors('captcha');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.70'])->postJson('/registerv2', ['cf-turnstile-response' => str_repeat('x', 2049)])->assertStatus(422);
        $this->assertDatabaseCount('users', 0);
        $this->assertSame('captcha_rejected', RegistrationSecurityEvent::first()->outcome);
        Http::assertNothingSent(); Mail::assertNothingSent();
    }

    public function test_valid_captcha_creates_the_account_once_and_local_replay_is_rejected(): void
    {
        $this->enableCaptcha();
        Http::fake(['challenges.cloudflare.com/*' => Http::response($this->captchaResponse())]);
        $this->postJson('/registerv2', ['cf-turnstile-response' => 'single-use-token'])->assertOk();
        $this->postJson('/registerv2', ['cf-turnstile-response' => 'single-use-token'])->assertStatus(422);
        $this->assertDatabaseCount('users', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && $request['secret'] === 'private-fixture-secret' && $request['response'] === 'single-use-token'
            && $request['remoteip'] === '127.0.0.1');
        $this->assertStringNotContainsString('single-use-token', RegistrationSecurityEvent::all()->toJson());
    }

    #[DataProvider('invalidCaptchas')]
    public function test_captcha_checks_success_hostname_and_action(array $changes): void
    {
        $this->enableCaptcha();
        Http::fake(['challenges.cloudflare.com/*' => Http::response($this->captchaResponse($changes))]);
        $this->postJson('/registerv2', ['cf-turnstile-response' => 'bad-token'])->assertStatus(422);
        $this->assertDatabaseCount('users', 0);
    }

    public static function invalidCaptchas(): array
    {
        return [[['success' => false]], [['success' => 'true']], [['success' => 1]], [['success' => null]],
            [['hostname' => 'attacker.example']], [['hostname' => ['sefar.test']]], [['action' => 'login']], [['action' => null]]];
    }

    #[DataProvider('registrationPaths')]
    public function test_each_registration_endpoint_rejects_a_direct_post_without_a_captcha(string $path): void
    {
        $this->enableCaptcha();
        $this->postJson($path, ['email' => 'persona@example.test'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
        $this->assertDatabaseCount('users', 0); Mail::assertNothingOutgoing(); Http::assertNothingSent();
    }

    public function test_captcha_audit_records_results_with_the_request_ip_and_no_tokens_or_secrets(): void
    {
        $this->enableCaptcha();
        $records = [];
        $logger = \Mockery::mock(\Psr\Log\LoggerInterface::class);
        $logger->shouldReceive('info')->times(3)->withArgs(function ($message, $context) use (&$records) { $records[] = $context; return true; });
        Log::shouldReceive('channel')->with('registration_security')->andReturn($logger);
        Http::fake(['challenges.cloudflare.com/*' => fn ($request) => Http::response($this->captchaResponse(
            $request['response'] === 'never-log-token' ? ['success' => false, 'error-codes' => ['timeout-or-duplicate', '<untrusted-value>', ['invalid']]] : []
        ))]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.71'])->withHeader('User-Agent', 'Security test browser')
            ->postJson('/registerv2', ['cf-turnstile-response' => 'never-log-token'])->assertUnprocessable();
        $this->travel(61)->seconds();
        $this->postJson('/registerv2', ['cf-turnstile-response' => 'never-log-another-token'])->assertOk();
        Setting::set('security.turnstile.enabled', '0');
        $this->postJson('/registerv2')->assertOk();
        $this->assertSame(['rejected', 'passed', 'disabled'], array_column(array_column($records, 'captcha'), 'result'));
        $this->assertSame(['timeout-or-duplicate'], $records[0]['captcha']['error_codes']);
        $this->assertSame('198.51.100.71', $records[0]['ip_address']);
        $this->assertSame('Security test browser', $records[0]['user_agent']);
        $this->assertSame('/registerv2', $records[0]['path']);
        $json = json_encode($records);
        foreach (['never-log-token', 'never-log-another-token', 'private-fixture-secret', '<untrusted-value>'] as $value) $this->assertStringNotContainsString($value, $json);
        $this->travelBack();
    }

    public static function productionDummyKeys(): array
    {
        return [['1x00000000000000000000AA', 'real-secret'], ['real-site-key', '1x0000000000000000000000000000000AA']];
    }

    #[DataProvider('productionDummyKeys')]
    public function test_production_refuses_dummy_site_or_secret_keys_even_when_enabled_in_environment(string $site, string $secret): void
    {
        $this->app['env'] = 'production';
        config(['registration_security.turnstile.enabled' => true, 'registration_security.turnstile.site_key' => $site,
            'registration_security.turnstile.secret_key' => $secret, 'registration_security.turnstile.hostnames' => ['sefar.test']]);
        $this->withSession(['_token' => str_repeat('c', 40)])
            ->postJson('/registerv2', ['_token' => str_repeat('c', 40), 'cf-turnstile-response' => 'dummy-token'])->assertStatus(503);
        $this->assertFalse(app(RegistrationCaptcha::class)->ready());
        $this->assertDatabaseCount('users', 0); Mail::assertNothingOutgoing(); Http::assertNothingSent();
    }

    public function test_provider_failure_or_unverified_credentials_fail_closed_without_creating_accounts(): void
    {
        $this->enableCaptcha();
        Http::fake(['challenges.cloudflare.com/*' => Http::response('Unavailable', 503)]);
        $this->postJson('/registerv2', ['cf-turnstile-response' => 'provider-offline'])->assertStatus(503)->assertHeader('X-Sefar-Protection', 'captcha_unavailable');
        Setting::set('security.turnstile.fingerprint', 'outdated');
        $this->postJson('/registerv2', ['cf-turnstile-response' => 'unverified'])->assertStatus(503);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('users', 0);
        Mail::assertNothingSent();
    }

    public function test_administrator_can_save_test_and_enable_turnstile_without_exposing_the_secret(): void
    {
        $this->settingsSchema();
        $admin = User::factory()->create()->syncRoles('Administrador');
        $this->actingAs($admin)->get(route('registration-security.index'))->assertOk()->assertSee('Registros y seguridad');
        $this->put(route('registration-security.captcha.enable'), ['enabled' => 1])->assertSessionHasErrors('captcha');
        $this->put(route('registration-security.captcha.credentials'), ['turnstile_site_key' => 'test-site-key',
            'turnstile_secret' => 'private-fixture-secret', 'turnstile_hostnames' => 'sefar.test'])->assertSessionHasNoErrors();
        if ($directory = getenv('SEFAR_SECURITY_PREVIEW_DIR')) file_put_contents($directory.'/security.html', $this->get(route('registration-security.index'))->assertOk()->getContent());
        $this->assertNotSame('private-fixture-secret', Setting::get('security.turnstile.secret_key'));
        $this->assertFalse(app(RegistrationCaptcha::class)->ready());
        Http::fake(['challenges.cloudflare.com/*' => Http::response($this->captchaResponse(['action' => 'security_settings']))]);
        $this->post(route('registration-security.captcha.test'), ['cf-turnstile-response' => 'admin-test-token'])->assertSessionHasNoErrors();
        $this->assertTrue(app(RegistrationCaptcha::class)->ready());
        $this->put(route('registration-security.captcha.enable'), ['enabled' => 1])->assertSessionHasNoErrors();
        $this->assertSame('1', Setting::get('security.turnstile.enabled'));
        $this->get(route('registration-security.index'))->assertOk()->assertDontSee('private-fixture-secret');
        $this->post(route('logout'));
        $response = $this->get(route('login'))->assertOk()->assertSee('data-action="login"', false)->assertSee('test-site-key')->assertDontSee('private-fixture-secret');
        if ($directory = getenv('SEFAR_SECURITY_PREVIEW_DIR')) file_put_contents($directory.'/login.html', $response->getContent());
    }

    public function test_only_internal_administrators_can_edit_security_even_with_a_permissive_gate(): void
    {
        $this->settingsSchema();
        $this->getJson(route('registration-security.index'))->assertUnauthorized();
        $seller = User::factory()->create()->syncRoles('Ventas');
        Gate::before(fn () => true);
        $this->actingAs($seller)->getJson(route('registration-security.index'))->assertForbidden();
        $this->putJson(route('registration-security.captcha.enable'), ['enabled' => 1])->assertForbidden();
        $this->putJson(route('registration-security.update'), [])->assertForbidden();
    }

    public function test_policy_cannot_block_the_current_admin_and_saved_pause_takes_effect(): void
    {
        $this->settingsSchema();
        $admin = User::factory()->create()->syncRoles('Administrador');
        $data = ['paused' => 1, 'blocked_ips' => '127.0.0.1', 'per_minute' => 4, 'per_hour' => 20, 'login_per_minute' => 10, 'login_per_hour' => 60];
        $this->actingAs($admin)->put(route('registration-security.update'), $data)->assertSessionHasErrors('blocked_ips');
        $data['blocked_ips'] = '68.164.180.177';
        $this->put(route('registration-security.update'), $data)->assertSessionHasNoErrors();
        $this->postJson('/registerv2')->assertStatus(503)->assertHeader('X-Sefar-Protection', 'paused');
        $this->get(route('registration-security.index'))->assertOk();
    }

    public function test_google_redirect_requires_a_verified_single_use_session_grant(): void
    {
        $this->enableCaptcha();
        Route::middleware(['web', 'guest'])->get('/auth/google', fn () => redirect('https://accounts.google.com/fixture'))->name('login.google.redirect');
        $this->get('/auth/google')->assertOk()->assertSee('Completa esta verificación para continuar con Google.');
        $this->post(route('security.google-captcha'))->assertSessionHasErrors('captcha');
        Http::fake(['challenges.cloudflare.com/*' => Http::response($this->captchaResponse(['action' => 'google_login']))]);
        $this->post(route('security.google-captcha'), ['cf-turnstile-response' => 'google-gate-token'])->assertRedirect('/auth/google');
        $this->get('/auth/google')->assertRedirect('https://accounts.google.com/fixture');
        $this->get('/auth/google')->assertOk()->assertSee('Completa esta verificación para continuar con Google.');
    }

    public function test_expired_or_outdated_google_grants_cannot_skip_verification(): void
    {
        $this->enableCaptcha();
        Route::middleware(['web', 'guest'])->get('/auth/google', fn () => redirect('https://accounts.google.com/fixture'))->name('login.google.redirect');
        $fingerprint = app(RegistrationCaptcha::class)->fingerprint(app(RegistrationCaptcha::class)->settings());
        foreach ([['expires_at' => now()->subSecond()->timestamp, 'fingerprint' => $fingerprint],
            ['expires_at' => now()->addMinutes(5)->timestamp, 'fingerprint' => 'outdated'], true] as $grant) {
            $this->withSession(['security.google_captcha_grant' => $grant])->get('/auth/google')
                ->assertOk()->assertSee('Completa esta verificación para continuar con Google.');
        }
        Http::assertNothingSent();
    }

    public function test_login_limit_is_per_ip_even_when_the_email_changes_and_separate_from_registration(): void
    {
        config(['registration_security.login_per_minute' => 2, 'registration_security.login_per_hour' => 3]);
        Route::middleware('web')->post('/login', fn () => response()->json(['ok' => true]));
        $this->postJson('/login', ['email' => 'first@example.test'])->assertOk();
        $this->postJson('/login', ['email' => 'second@example.test'])->assertOk();
        $this->postJson('/login', ['email' => 'third@example.test'])->assertStatus(429);
        $this->postJson('/registerv2')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.81'])->postJson('/login')->assertOk();
    }

    public function test_failed_rate_limit_storage_does_not_allow_unprotected_registrations(): void
    {
        Cache::partialMock()->shouldReceive('lock')->andThrow(new \RuntimeException('Fixture unavailable'));
        $this->postJson('/registerv2')->assertStatus(503)->assertHeader('X-Sefar-Protection', 'limiter_unavailable');
        $this->assertDatabaseCount('users', 0);
        Mail::assertNothingSent();
    }

    public function test_successful_login_is_linked_to_the_account_in_the_security_log(): void
    {
        $user = User::factory()->create();
        Route::middleware('web')->post('/login', function () use ($user) {
            auth()->login($user);
            return response('OK');
        });
        $this->post('/login')->assertOk();
        $event = RegistrationSecurityEvent::sole();
        $this->assertSame('authenticated', $event->outcome);
        $this->assertSame($user->id, $event->user_id);
    }
}
