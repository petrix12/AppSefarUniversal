<?php

namespace Tests\Feature;

use App\Http\Controllers\BancaOnlineController;
use App\Http\Middleware\AuditRequests;
use App\Models\{Compras, QuickPayment, Servicio, User};
use App\Services\{QuickPaymentStripeGateway, RegistrationSecurity};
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
        return ['request_key' => str_repeat('b', 64), 'payer_name' => 'Persona pagadora', 'payer_email' => 'payer@example.test',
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

    public function test_rejected_verification_preserves_form_data_without_flashing_the_captcha_token(): void
    {
        $this->siteverify('bank_checkout', ['success' => false]);
        $this->from(route('quick-payments.create'))->post(route('quick-payments.store'), $this->payload() + ['cf-turnstile-response' => 'invalid-token'])
            ->assertRedirect(route('quick-payments.create'))->assertSessionHasErrors('captcha')
            ->assertSessionHasInput('payer_email', 'payer@example.test')->assertSessionHasInput('request_key', str_repeat('b', 64))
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
            'payer_name' => 'Persona', 'payer_email' => 'payer@example.test', 'amount_minor' => 100, 'currency' => 'EUR',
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
            ->assertSee('bank-site-key')->assertDontSee('private-bank-secret');
        $this->assertSame(1, substr_count($response->getContent(), 'challenges.cloudflare.com/turnstile/v0/api.js'));
        if ($folder = getenv('SEFAR_BANK_PREVIEW_DIR')) file_put_contents($folder.'/bank-current.html', $response->getContent());
    }

    public function test_archived_configuration_and_dynamic_card_step_include_their_widgets(): void
    {
        Schema::table('servicios', function (Blueprint $table) {
            $table->string('categoria')->default('banca_online_2026'); $table->string('tipo')->default('servicio');
            $table->text('descripcion_publica')->nullable(); $table->boolean('activo')->default(true); $table->integer('orden')->default(0); $table->json('metadata')->nullable();
        });
        config(['banca_online.countries' => ['espana' => ['label' => 'España', 'service_name' => 'Española Sefardi', 'public_enabled' => true]],
            'banca_online.plans' => ['plan-demo' => ['title' => 'Plan de prueba', 'summary' => 'Tu próximo paso', 'enabled' => true, 'service_scope' => ['espana']]]]);
        $component = Servicio::create(['id_hubspot' => 'component', 'nombre' => 'Servicio incluido', 'precio' => 100,
            'metadata' => ['record_type' => 'component', 'country_slug' => 'espana', 'plan_slug' => 'plan-demo']]);
        $package = Servicio::create(['id_hubspot' => 'package', 'nombre' => 'Modalidad de prueba', 'precio' => 100,
            'metadata' => ['record_type' => 'package', 'country_slug' => 'espana', 'plan_slug' => 'plan-demo', 'component_ids' => [$component->id]]]);
        $page = $this->get(route('banca-online.configure.country', ['country' => 'espana', 'plan' => 'plan-demo']))->assertOk()
            ->assertSee('data-action="bank_checkout"', false)->assertSee('data-lookup-url=', false);
        $this->assertSame(1, substr_count($page->getContent(), 'challenges.cloudflare.com/turnstile/v0/api.js'));
        $client = User::factory()->create(['email' => 'existing@example.test', 'servicio' => 'Española Sefardi']);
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
