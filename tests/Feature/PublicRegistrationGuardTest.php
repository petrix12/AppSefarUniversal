<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\{RegistrationSecurityEvent, Setting, User};
use App\Services\{PublicRegistrationGuard, RegistrationSecurity};
use Illuminate\Support\Facades\{Cache, DB, Http, Mail, Queue, Schema};
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PublicRegistrationGuardTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'session.driver' => 'array', 'app.key' => 'base64:'.base64_encode(str_repeat('r', 32)),
            'registration_security.turnstile.enabled' => false, 'registration_security.blocked_ips' => [],
            'registration_security.paused' => false, 'registration_security.per_minute' => 60,
            'registration_security.per_hour' => 1000,
            'logging.channels.registration_security' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]]);
        DB::purge('sqlite'); Cache::flush(); Mail::fake(); Queue::fake(); Http::preventStrayRequests();
        $this->withoutMiddleware(AuditRequests::class);
        $this->createRegistrationSchema();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2026_05_07_100000_create_settings_table.php',
            'database/migrations/2026_12_18_180000_create_registration_security_events.php',
        ]])->assertSuccessful();
    }

    public static function suspiciousNames(): array
    {
        return array_map(fn ($name) => [$name], ['Test', 'TEST2', 'Probe', 'probe123', 'Zeta Probe', 'example',
            'Tést', 'PrÓbe', "te\u{200B}st", 'T.E.S.T.', 'Juan T E S T', 'testprobe2', 't1e2s3t4', 'ＴＥＳＴ']);
    }

    #[DataProvider('suspiciousNames')]
    public function test_direct_registerv2_submission_rejects_known_test_names_before_any_write_or_notification(string $name): void
    {
        $this->postJson('/registerv2', ['nombres' => $name, 'apellidos' => 'García', 'email' => 'persona@correo.invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('nombres');
        foreach (['users', 'agclientes', 'compras', 'facturas'] as $table) $this->assertDatabaseCount($table, 0);
        $event = RegistrationSecurityEvent::sole();
        $this->assertSame('blocked_name', $event->outcome);
        $this->assertSame('/registerv2', $event->path);
        Mail::assertNothingOutgoing(); Queue::assertNothingPushed(); Http::assertNothingSent();
    }

    public function test_last_names_are_checked_too_and_html_errors_preserve_no_credentials_or_captcha_tokens(): void
    {
        $this->from('/registerv2')->post('/registerv2', ['nombres' => 'María', 'apellidos' => 'Probe2',
            'email' => 'maria@correo.invalid', 'password' => 'never-flash-password', 'password_confirmation' => 'never-flash-password',
            'cf-turnstile-response' => 'never-flash-token'])
            ->assertRedirect('/registerv2')->assertSessionHasErrors('apellidos')
            ->assertSessionHas('_old_input.nombres', 'María')->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation')->assertSessionMissing('_old_input.cf-turnstile-response');
        $this->assertDatabaseCount('users', 0);
    }

    public static function realNames(): array
    {
        return array_map(fn ($name) => [$name], ['María José Testa', 'John Probert', 'Esteban', 'Contestación',
            'Ana de la Cruz', "O’Connor", 'Jean-Pierre', '张伟', 'Ольга Иванова', 'محمد علي', 'Ma', 'José García']);
    }

    #[DataProvider('realNames')]
    public function test_known_words_do_not_reject_real_names_or_unfamiliar_languages(string $name): void
    {
        $guard = app(PublicRegistrationGuard::class);
        $this->assertFalse($guard->blockedName($name, ['test', 'example', 'probe']));
        $guard->validate(['name' => $name, 'email' => 'persona@correo.invalid']);
        $this->assertDatabaseCount('registration_security_events', 0);
    }

    public static function rejectedEmails(): array
    {
        return [['qa17976502213516658@ex.com'], [' QA17976502213516658@EX.COM '], ['qa17976502213516658@ex.com.'],
            ['name@example.com'], ['name@sub.example.org'], ['name@EXAMPLE.COM.']];
    }

    #[DataProvider('rejectedEmails')]
    public function test_exact_email_and_reserved_example_domains_are_rejected_before_registration(string $email): void
    {
        $this->postJson('/registerv2', ['nombres' => 'María', 'apellidos' => 'García', 'email' => $email])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame('blocked_email', RegistrationSecurityEvent::sole()->outcome);
        $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('agclientes', 0);
        Mail::assertNothingOutgoing(); Http::assertNothingSent();
    }

    public function test_email_rules_match_domain_boundaries_and_do_not_block_other_addresses_without_a_rule(): void
    {
        config(['registration_security.blocked_email_terms' => []]); Cache::forget(RegistrationSecurity::CACHE);
        $guard = app(PublicRegistrationGuard::class);
        foreach (['another@correo.invalid', 'person@notexample.com', 'person@example.com.other.invalid'] as $email) $guard->validate(['email' => $email]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_honeypot_rejects_a_direct_post_and_records_no_submitted_values(): void
    {
        $this->postJson('/registerv2', ['registration_website' => 'never-log-bot-value', 'nombres' => 'María'])
            ->assertUnprocessable()->assertJsonValidationErrors('registration_website');
        $event = RegistrationSecurityEvent::sole();
        $this->assertSame('honeypot_rejected', $event->outcome);
        $this->assertStringNotContainsString('never-log-bot-value', $event->toJson());
        $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('agclientes', 0);
        Mail::assertNothingOutgoing(); Http::assertNothingSent();
    }

    public function test_array_names_are_validation_errors_and_cannot_reach_legacy_writes(): void
    {
        $this->postJson('/registerv2', ['nombres' => ['test'], 'apellidos' => 'García', 'email' => 'persona@correo.invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('nombres');
        $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('agclientes', 0);
        Mail::assertNothingOutgoing();
    }

    public static function otherPublicCreators(): array
    {
        return [[\App\Actions\Fortify\CreateNewUser::class, 'create'],
            [\App\Http\Controllers\Auth\RegisteredUserController::class, 'store'],
            [\App\Http\Controllers\ProveedorRegisterController::class, 'store']];
    }

    #[DataProvider('otherPublicCreators')]
    public function test_legacy_and_coordinator_creation_actions_validate_before_writing(string $class, string $method): void
    {
        $input = ['name' => 'Test123', 'nombres' => 'Test123', 'email' => 'persona@correo.invalid'];
        try {
            app($class)->{$method}($method === 'create' ? $input : \Illuminate\Http\Request::create('/register', 'POST', $input));
            $this->fail('The public creation action accepted a blocked name.');
        } catch (ValidationException $exception) { $this->assertNotEmpty($exception->errors()); }
        $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('agclientes', 0);
        Mail::assertNothingOutgoing(); Http::assertNothingSent();
    }

    public function test_administrator_can_edit_clear_and_immediately_apply_the_lists(): void
    {
        Role::findOrCreate('Administrador');
        $admin = User::factory()->create()->syncRoles('Administrador');
        $this->actingAs($admin);
        $this->get(route('registration-security.index'))->assertOk()->assertSee('Palabras bloqueadas en nombres y apellidos')
            ->assertSee('Direcciones de correo bloqueadas')->assertSee('Dominios de correo bloqueados');
        $data = ['blocked_ips' => '', 'paused' => 0, 'per_minute' => 5, 'per_hour' => 20,
            'login_per_minute' => 10, 'login_per_hour' => 60,
            'blocked_name_terms' => "TEST\nProbe\ntest", 'blocked_emails' => "Bloqueado@EX.COM\n bloqueado@ex.com",
            'blocked_email_terms' => "TEST\nPROBE",
            'blocked_email_domains' => "TEMPORAL.TEST."];
        $this->putJson(route('registration-security.update'), $data)->assertRedirect()->assertSessionHasNoErrors();
        $policy = app(RegistrationSecurity::class)->policy();
        $this->assertSame(['test', 'probe'], $policy['blocked_name_terms']);
        $this->assertSame(['bloqueado@ex.com'], $policy['blocked_emails']);
        $this->assertSame(['temporal.test'], $policy['blocked_email_domains']);
        $data = array_replace($data, ['blocked_name_terms' => '', 'blocked_email_terms' => '', 'blocked_emails' => '', 'blocked_email_domains' => '']);
        $this->putJson(route('registration-security.update'), $data)->assertRedirect()->assertSessionHasNoErrors();
        app(PublicRegistrationGuard::class)->validate(['name' => 'Test', 'email' => 'qa17976502213516658@ex.com']);
        $this->assertSame([], app(RegistrationSecurity::class)->policy()['blocked_name_terms']);
    }

    public static function newBlockedEmailPatterns(): array
    {
        return array_map(fn ($email) => [$email], ['test123@gmail.com', 'probe.123@gmail.com', 'example@gmail.com', 'qa@ex.net',
            'persona@sefaruniversal.eu', 'persona@sefaruniversal.com', 'persona@sefarvzla.com', 'persona@mail.sefarvzla.com',
            'persona@sefarvzla.net', 'persona@sefaruniversal.org']);
    }

    #[DataProvider('newBlockedEmailPatterns')]
    public function test_test_email_patterns_and_internal_domains_cannot_create_public_accounts(string $email): void
    {
        $this->postJson('/registerv2', ['email' => $email, 'nombres' => 'María', 'apellidos' => 'García'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('agclientes', 0); Mail::assertNothingOutgoing();
    }

    public function test_normal_email_names_are_not_blocked_by_partial_keyword_matches(): void
    {
        foreach (['alex@gmail.com', 'alexandra@correo.invalid', 'testa@correo.invalid', 'probert@correo.invalid'] as $email) {
            app(PublicRegistrationGuard::class)->validate(['email' => $email]);
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_existing_saved_policy_keeps_the_new_defaults_until_explicitly_edited(): void
    {
        Setting::set('security.registrations', json_encode(['per_minute' => 7])); Cache::forget(RegistrationSecurity::CACHE);
        $policy = app(RegistrationSecurity::class)->policy();
        $this->assertSame(7, $policy['per_minute']);
        $this->assertContains('test', $policy['blocked_name_terms']);
        $this->assertContains('qa17976502213516658@ex.com', $policy['blocked_emails']);
        $this->assertFalse(Schema::hasColumn('users', 'blocked_name_terms'));
    }

    public function test_defaults_apply_even_if_deployment_has_an_old_config_cache(): void
    {
        $old = config('registration_security');
        unset($old['blocked_name_terms'], $old['blocked_emails'], $old['blocked_email_domains']);
        config(['registration_security' => $old]);
        $this->postJson('/registerv2', ['nombres' => 'Test2'])->assertUnprocessable()->assertJsonValidationErrors('nombres');
        $this->assertContains('qa17976502213516658@ex.com', app(RegistrationSecurity::class)->policy()['blocked_emails']);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_invalid_list_entries_are_rejected_without_overwriting_the_policy(): void
    {
        Role::findOrCreate('Administrador');
        $this->actingAs(User::factory()->create()->syncRoles('Administrador'));
        $data = ['blocked_ips' => '', 'paused' => 0, 'per_minute' => 5, 'per_hour' => 20, 'login_per_minute' => 10, 'login_per_hour' => 60];
        foreach (['blocked_name_terms' => 'test.*', 'blocked_emails' => '*@ex.com', 'blocked_email_domains' => 'https://ex.com/path'] as $field => $value) {
            $this->putJson(route('registration-security.update'), $data + [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertSame(PublicRegistrationGuard::DEFAULT_NAME_TERMS, app(RegistrationSecurity::class)->policy()['blocked_name_terms']);
        $this->assertNull(Setting::get('security.registrations'));
    }
}
