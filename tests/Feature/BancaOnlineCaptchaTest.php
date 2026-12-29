<?php

namespace Tests\Feature;

use App\Http\Controllers\BancaOnlineController;
use App\Http\Middleware\AuditRequests;
use App\Models\{Compras, QuickPayment, Servicio, User};
use App\Services\{PublicRegistrationGuard, QuickPaymentStripeGateway, RegistrationSecurity};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Cache, DB, Http, Mail, Queue, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BancaOnlineCaptchaTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration_security.email_verification_required' => true]);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'session.driver' => 'array', 'app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'services.stripe.key' => 'pk_test_bank', 'services.stripe.secret' => 'sk_test_bank',
            'services.stripe.quick_payment_webhook_secret' => 'whsec_bank_test', 'services.hubspot.key' => 'test-only',
            'registration_security.turnstile.enabled' => true, 'registration_security.turnstile.site_key' => 'bank-site-key',
            'registration_security.turnstile.secret_key' => 'private-bank-secret', 'registration_security.turnstile.hostnames' => ['sefar.test']]);
        DB::purge('sqlite'); Cache::flush(); Http::preventStrayRequests(); Mail::fake(); Queue::fake();
        $this->withoutMiddleware(AuditRequests::class);
        $this->createRegistrationSchema();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2026_12_14_100000_create_quick_payments_table.php',
            'database/migrations/2026_12_14_110000_add_invoice_details_to_quick_payments.php',
        ]])->assertSuccessful();
    }

    private function payload(): array
    {
        return ['request_key' => str_repeat('b', 64), 'payer_name' => 'Persona pagadora', 'payer_email' => 'payer@correo.invalid',
            'payment_concept' => 'Inicial de investigación', 'amount' => '500.00'];
    }

    private function siteverify(string $action = 'bank_checkout', array $changes = []): void
    {
        Http::fake(['challenges.cloudflare.com/*' => Http::response(array_replace(['success' => true, 'hostname' => 'sefar.test', 'action' => $action], $changes))]);
    }

    public static function bankRoutes(): array
    {
        return [
            ['quick-payments.store', [], 'bank_checkout'], ['quick-payments.alias.store', [], 'bank_checkout'],
            ['banca-online.checkout', ['plan' => 'plan-demo'], 'bank_checkout'],
            ['banca-online.checkout.country', ['country' => 'espana', 'plan' => 'plan-demo'], 'bank_checkout'],
            ['banca-online.payment.process', ['token' => str_repeat('Gk', 32)], 'bank_payment'],
        ];
    }

    #[DataProvider('bankRoutes')]
    public function test_every_bank_submission_rejects_missing_tokens_before_any_financial_or_registration_work(string $route, array $parameters, string $action): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('create');
        $this->partialMock(BancaOnlineController::class)->shouldNotReceive('checkout', 'checkoutForCountry', 'processPayment');
        $this->postJson(route($route, $parameters), $this->payload())->assertUnprocessable()->assertJsonValidationErrors('captcha');
        $this->assertDatabaseCount('quick_payments', 0); $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('compras', 0);
        Http::assertNothingSent(); Mail::assertNothingOutgoing();
    }

    #[DataProvider('bankRoutes')]
    public function test_provider_failure_stops_every_bank_submission(string $route, array $parameters, string $action): void
    {
        Http::fake(['challenges.cloudflare.com/*' => Http::response('Unavailable', 503)]);
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('create');
        $this->partialMock(BancaOnlineController::class)->shouldNotReceive('checkout', 'checkoutForCountry', 'processPayment');
        $this->postJson(route($route, $parameters), $this->payload() + ['cf-turnstile-response' => 'unavailable'])
            ->assertStatus(503)->assertHeader('Retry-After', '60');
        $this->assertDatabaseCount('quick_payments', 0); $this->assertDatabaseCount('users', 0); Mail::assertNothingOutgoing();
    }

    public function test_verified_guest_payment_keeps_its_reference_and_requires_a_fresh_token_on_retry(): void
    {
        $this->siteverify();
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()->andReturn([
            'id' => 'cs_test_bank', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/pay/bank',
        ]);
        $payload = $this->payload() + ['cf-turnstile-response' => 'used-once'];
        $this->post(route('quick-payments.store'), $payload)->assertRedirect('https://checkout.stripe.com/c/pay/bank');
        $this->postJson(route('quick-payments.alias.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('captcha');
        $payload['cf-turnstile-response'] = 'fresh-retry';
        $this->post(route('quick-payments.alias.store'), $payload)->assertRedirect('https://checkout.stripe.com/c/pay/bank');
        $this->assertDatabaseCount('quick_payments', 1); $this->assertDatabaseCount('users', 0); Http::assertSentCount(2);
    }

    public static function publicPaymentRoutes(): array
    {
        return [['quick-payments.store'], ['quick-payments.alias.store']];
    }

    #[DataProvider('publicPaymentRoutes')]
    public function test_corporate_email_excluded_from_registration_can_pay_with_a_valid_captcha(string $route): void
    {
        $this->siteverify();
        config(['registration_security.blocked_email_terms' => PublicRegistrationGuard::DEFAULT_EMAIL_TERMS,
            'registration_security.blocked_email_domains' => PublicRegistrationGuard::DEFAULT_EMAIL_DOMAINS]);
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->withArgs(fn ($payload) => $payload['customer_email'] === 'pagador@sefarvzla.com')
            ->andReturn(['id' => 'cs_test_corporate', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/pay/corporate']);
        $payload = array_replace($this->payload(), ['payer_email' => 'pagador@sefarvzla.com',
            'cf-turnstile-response' => 'verified-corporate-email']);
        $this->post(route($route), $payload)->assertRedirect('https://checkout.stripe.com/c/pay/corporate');

        $this->assertSame('pagador@sefarvzla.com', QuickPayment::sole()->payer_email);
        $this->assertDatabaseCount('quick_payments', 1);
        $this->assertDatabaseCount('users', 0);
        Http::assertSentCount(1);
        Mail::assertNothingOutgoing();
    }

    public function test_rejected_verification_preserves_form_data_without_flashing_the_captcha_token(): void
    {
        $this->siteverify('bank_checkout', ['success' => false]);
        $this->from(route('quick-payments.create'))->post(route('quick-payments.store'), $this->payload() + ['cf-turnstile-response' => 'invalid-token'])
            ->assertRedirect(route('quick-payments.create'))->assertSessionHasErrors('captcha')
            ->assertSessionHasInput('payer_email', 'payer@correo.invalid')->assertSessionHasInput('request_key', str_repeat('b', 64))
            ->assertSessionMissing('_old_input.cf-turnstile-response');
        $this->assertDatabaseCount('quick_payments', 0);
    }

    public function test_gateway_failure_keeps_the_payment_reference_without_reusing_the_consumed_captcha(): void
    {
        $this->siteverify();
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->andThrow(\Stripe\Exception\ApiConnectionException::factory('Provider unavailable'));
        $this->from(route('quick-payments.create'))->post(route('quick-payments.store'), $this->payload() + ['cf-turnstile-response' => 'consumed-before-provider'])
            ->assertRedirect(route('quick-payments.create'))->assertSessionHasErrors('payment')
            ->assertSessionHasInput('request_key', str_repeat('b', 64))->assertSessionMissing('_old_input.cf-turnstile-response');
        $this->assertSame('pending', QuickPayment::sole()->status);
    }

    public function test_card_payment_requires_its_own_action_and_accepts_a_valid_bank_payment_token(): void
    {
        $action = 'bank_checkout';
        Http::fake(['challenges.cloudflare.com/*' => function () use (&$action) {
            return Http::response(['success' => true, 'hostname' => 'sefar.test', 'action' => $action]);
        }]);
        $this->partialMock(BancaOnlineController::class)->shouldReceive('processPayment')->once()->andReturn(response()->json(['success' => true]));
        $url = route('banca-online.payment.process', ['token' => str_repeat('Xz', 32)]);
        $this->postJson($url, ['cf-turnstile-response' => 'wrong-stage'])->assertUnprocessable();
        $action = 'bank_payment';
        $this->postJson($url, ['cf-turnstile-response' => 'correct-stage'])->assertOk()->assertJson(['success' => true]);
    }

    public function test_confirmations_and_stripe_webhooks_are_not_challenged(): void
    {
        $this->postJson(route('quick-payments.webhook'), [])->assertBadRequest()->assertDontSee('captcha');
        Http::assertNothingSent();
        $payment = QuickPayment::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'token_hash' => hash('sha256', str_repeat('a', 64)),
            'payer_name' => 'Persona', 'payer_email' => 'payer@correo.invalid', 'amount_minor' => 100, 'currency' => 'EUR',
            'stripe_mode' => 'test', 'status' => 'paid', 'paid_at' => now(), 'payment_concept' => 'Consulta']);
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('retrieve');
        $this->get(route('quick-payments.status', str_repeat('a', 64)))->assertOk()->assertDontSee('data-sefar-turnstile');
    }

    public function test_bank_forms_share_the_ip_limit_across_their_aliases(): void
    {
        config(['registration_security.capture_per_minute' => 1]);
        $this->postJson(route('quick-payments.store'), $this->payload())->assertUnprocessable();
        $this->postJson(route('quick-payments.alias.store'), $this->payload())->assertStatus(429)->assertHeader('Retry-After');
        $this->postJson(route('banca-online.checkout.country', ['country' => 'espana', 'plan' => 'plan-demo']), [])->assertStatus(429);
        $this->assertDatabaseCount('quick_payments', 0); Http::assertNothingSent();
    }

    public function test_the_current_payment_form_uses_the_shared_configuration_and_contains_no_secret(): void
    {
        $response = $this->get(route('quick-payments.create'))->assertOk()->assertSee('data-action="bank_checkout"', false)
            ->assertSee('bank-site-key')->assertSee('name="registration_website"', false)->assertDontSee('private-bank-secret');
        $this->assertSame(1, substr_count($response->getContent(), 'challenges.cloudflare.com/turnstile/v0/api.js'));
        if ($folder = getenv('SEFAR_BANK_PREVIEW_DIR')) file_put_contents($folder.'/bank-current.html', $response->getContent());
    }

    public function test_archived_configuration_and_dynamic_card_step_include_their_widgets(): void
    {
        $package = $this->catalogPackage();
        $page = $this->get(route('banca-online.configure.country', ['country' => 'espana', 'plan' => 'plan-demo']))->assertOk()
            ->assertSee('data-action="bank_checkout"', false)->assertSee('data-lookup-url=', false)->assertSee('name="registration_website"', false)
            ->assertSee('data-registration-email', false)->assertSee('data-response-field="false"', false);
        $this->assertSame(1, substr_count($page->getContent(), 'challenges.cloudflare.com/turnstile/v0/api.js'));
        $client = User::factory()->create(['email' => 'existing@correo.invalid', 'servicio' => 'Española Sefardi']);
        $this->siteverify();
        $response = $this->postJson(route('banca-online.checkout.country', ['country' => 'espana', 'plan' => 'plan-demo']),
            ['email' => $client->email, 'package_id' => $package->id, 'cf-turnstile-response' => 'configuration-token'])->assertOk();
        $widget = $response->json('checkout.captcha_html');
        $this->assertStringContainsString('data-action="bank_payment"', $widget);
        $this->assertStringNotContainsString('<script', $widget); $this->assertStringNotContainsString('private-bank-secret', $widget);
        $payment = $this->get($response->json('checkout.payment_url'))->assertOk()->assertSee('data-action="bank_payment"', false);
        if ($folder = getenv('SEFAR_BANK_PREVIEW_DIR')) {
            file_put_contents($folder.'/bank-configurator.html', $page->getContent()); file_put_contents($folder.'/bank-card.html', $payment->getContent());
            file_put_contents($folder.'/checkout.json', json_encode($response->json('checkout'), JSON_THROW_ON_ERROR));
        }
        Mail::assertNothingOutgoing();
    }

    private function catalogPackage(): Servicio
    {
        Schema::table('servicios', function (Blueprint $table) {
            $table->string('categoria')->default('banca_online_2026'); $table->string('tipo')->default('servicio');
            $table->text('descripcion_publica')->nullable(); $table->boolean('activo')->default(true); $table->integer('orden')->default(0); $table->json('metadata')->nullable();
        });
        config(['banca_online.countries' => ['espana' => ['label' => 'España', 'service_name' => 'Española Sefardi', 'public_enabled' => true]],
            'banca_online.plans' => ['plan-demo' => ['title' => 'Plan de prueba', 'summary' => 'Tu próximo paso', 'enabled' => true, 'service_scope' => ['espana']]]]);
        $component = Servicio::create(['id_hubspot' => 'component', 'nombre' => 'Servicio incluido', 'precio' => 100,
            'metadata' => ['record_type' => 'component', 'country_slug' => 'espana', 'plan_slug' => 'plan-demo']]);
        return Servicio::create(['id_hubspot' => 'package', 'nombre' => 'Modalidad de prueba', 'precio' => 100,
            'metadata' => ['record_type' => 'package', 'country_slug' => 'espana', 'plan_slug' => 'plan-demo', 'component_ids' => [$component->id]]]);
    }

    public function test_a_new_bank_account_and_purchase_are_created_only_after_its_email_link_is_confirmed(): void
    {
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_19_150000_create_pending_registrations_table.php'])->assertSuccessful();
        Schema::table('users', fn (Blueprint $table) => $table->string('tiene_hermanos')->nullable());
        $package = $this->catalogPackage();
        Http::fake(['challenges.cloudflare.com/*' => fn ($request) => Http::response(['success' => true, 'hostname' => 'sefar.test',
            'action' => str_starts_with($request['response'], 'email-') ? 'registration_email' : 'bank_checkout'])]);
        $url = route('banca-online.checkout.country', ['country' => 'espana', 'plan' => 'plan-demo']);
        $input = ['email' => 'nueva@correo.invalid', 'nombres' => 'María', 'apellidos' => 'García', 'package_id' => $package->id,
            'phone' => '000000000', 'passport' => 'CONFIRM-BANK-123', 'pais_de_nacimiento' => 'Venezuela', 'referido' => 'Sitio web',
            'tiene_hermanos' => '0', 'acepta_comunicaciones' => true, 'acepta_datos' => true];
        $this->postJson($url, $input + ['cf-turnstile-response' => 'before-confirmation'])->assertUnprocessable()->assertJsonValidationErrors('email');
        foreach (['users', 'agclientes', 'compras'] as $table) $this->assertDatabaseCount($table, 0); Mail::assertNothingOutgoing();
        $this->postJson(route('registration-email.send'), ['email' => $input['email'], 'cf-turnstile-response' => 'email-bank'])->assertOk();
        $this->get(Mail::sent(\App\Mail\ConfirmRegistrationEmail::class)->sole()->confirmationUrl)->assertOk();
        $this->postJson($url, $input + ['cf-turnstile-response' => 'after-confirmation'])->assertOk();
        foreach (['users', 'agclientes', 'compras'] as $table) $this->assertDatabaseCount($table, 1);
        $this->assertDatabaseCount('pending_registrations', 0);
    }

    public function test_a_valid_captcha_does_not_allow_test_names_invalid_emails_or_honeypots_into_quick_payments(): void
    {
        $this->siteverify();
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('create');
        foreach (['quick-payments.store', 'quick-payments.alias.store'] as $route) {
            foreach (['payer_name' => 'TEST2 PROBE2', 'payer_email' => 'correo-sin-arroba', 'registration_website' => 'bot'] as $field => $value) {
                $this->postJson(route($route), array_replace($this->payload(), [$field => $value, 'cf-turnstile-response' => (string) \Illuminate\Support\Str::uuid()]))
                    ->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
        $this->assertDatabaseCount('quick_payments', 0); $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('compras', 0);
        Mail::assertNothingOutgoing(); Http::assertSentCount(6);
    }

    public function test_archived_bank_rejects_test_registration_data_without_preventing_an_existing_account_from_continuing(): void
    {
        $package = $this->catalogPackage(); $this->siteverify();
        $url = route('banca-online.checkout.country', ['country' => 'espana', 'plan' => 'plan-demo']);
        $payload = ['email' => 'person@correo.invalid', 'package_id' => $package->id, 'nombres' => 'María', 'apellidos' => 'García'];
        foreach (['nombres' => 'testprobe', 'email' => 'qa17976502213516658@ex.com', 'registration_website' => 'bot'] as $field => $value) {
            $this->postJson($url, array_replace($payload, [$field => $value, 'cf-turnstile-response' => (string) \Illuminate\Support\Str::uuid()]))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertDatabaseCount('users', 0); $this->assertDatabaseCount('agclientes', 0); $this->assertDatabaseCount('compras', 0);
        User::factory()->create(['name' => 'Test', 'email' => 'qa17976502213516658@ex.com', 'servicio' => 'Española Sefardi']);
        $this->postJson($url, ['email' => 'qa17976502213516658@ex.com', 'package_id' => $package->id, 'cf-turnstile-response' => 'existing-account-token'])->assertOk();
        $this->assertDatabaseCount('users', 1); $this->assertDatabaseCount('compras', 1); Mail::assertNothingOutgoing();
    }

    public function test_bank_capabilities_are_redacted_from_both_audit_paths_and_referrers(): void
    {
        $token = str_repeat('Xz', 32);
        $request = \Illuminate\Http\Request::create('/banca-online-2026-anterior/pago/'.$token.'/stripe', 'POST', [], [], [],
            ['HTTP_REFERER' => 'https://sefar.test/banca-online-2026-anterior/pago/'.$token]);
        app(RegistrationSecurity::class)->start($request);
        $context = $request->attributes->get(RegistrationSecurity::CONTEXT);
        $this->assertSame('/banca-online-2026-anterior/pago/[oculto]/stripe', $context['path']);
        $this->assertStringNotContainsString($token, json_encode($context));
    }
}
