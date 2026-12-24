<?php

namespace Tests\Feature;

use App\Models\QuickPayment;
use App\Services\{QuickPaymentCheckout, QuickPaymentStripeGateway};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Tests\TestCase;

class QuickPaymentElementsSessionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'session.driver' => 'array', 'services.stripe.secret' => 'sk_test_fixture',
            'services.stripe.key' => 'pk_test_fixture', 'app.key' => 'base64:'.base64_encode(str_repeat('q', 32))]);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        (require database_path('migrations/2026_12_14_100000_create_quick_payments_table.php'))->up();
        (require database_path('migrations/2026_12_14_110000_add_invoice_details_to_quick_payments.php'))->up();
        (require database_path('migrations/2026_12_24_090000_add_beneficiary_details_to_quick_payments.php'))->up();
        (require database_path('migrations/2026_12_24_130000_add_checkout_ui_to_quick_payments.php'))->up();
    }

    private function data(string $key = ''): array
    {
        return ['request_key' => $key ?: str_repeat('a', 64), 'payment_concept' => 'Consulta',
            'payer_name' => 'Persona', 'payer_email' => 'persona@example.test', 'amount' => '12.34'];
    }

    private function stripeSessionData(QuickPayment $payment, array $changes = []): array
    {
        return array_replace(['id' => 'cs_test_elements', 'object' => 'checkout.session', 'ui_mode' => 'elements', 'status' => 'open',
            'livemode' => false, 'url' => null, 'client_secret' => 'cs_test_elements_secret_fixture',
            'amount_total' => $payment->amount_minor, 'currency' => 'eur', 'client_reference_id' => $payment->uuid,
            'metadata' => ['sefar_flow' => 'quick_payment', 'quick_payment' => $payment->uuid]], $changes);
    }

    public function test_elements_session_is_created_and_secret_is_returned_without_persisting_it(): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()->withArgs(function ($payload) {
            $this->assertSame('elements', $payload['ui_mode']);
            $this->assertSame(['enabled' => false], $payload['adaptive_pricing']);
            $this->assertStringContainsString('/pago-rapido/', $payload['return_url']);
            $this->assertArrayNotHasKey('success_url', $payload);
            $this->assertArrayNotHasKey('cancel_url', $payload);
            $this->assertSame(['card'], $payload['allowed_payment_method_types']);
            return true;
        })->andReturnUsing(fn () => $this->stripeSessionData(QuickPayment::firstOrFail()));

        $service = app(QuickPaymentCheckout::class);
        $payment = $service->begin($this->data(), 'elements');
        $this->assertSame('cs_test_elements_secret_fixture', $service->elementsClientSecret($payment));
        $this->assertSame('elements', $payment->checkout_ui);
        $this->assertStringNotContainsString('client_secret', json_encode($payment->getAttributes()));
        $this->assertStringNotContainsString('cs_test_elements_secret_fixture', json_encode($payment->toArray()));

        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('create');
        $retry = $service->begin($this->data(), 'elements');
        $this->assertSame($payment->checkout_session_id, $retry->checkout_session_id);
    }

    public function test_request_key_cannot_be_reused_for_another_checkout_ui(): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->andReturnUsing(fn () => $this->stripeSessionData(QuickPayment::firstOrFail()));
        $service = app(QuickPaymentCheckout::class);
        $service->begin($this->data(), 'elements');
        try {
            $service->begin($this->data(), 'hosted_page');
            $this->fail('Expected checkout UI conflict.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public function test_elements_requires_a_publishable_key_for_the_active_stripe_mode(): void
    {
        config(['services.stripe.key' => 'pk_live_mismatch']);
        $this->assertFalse(app(QuickPaymentCheckout::class)->embeddedConfigured());
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('create');
        try {
            app(QuickPaymentCheckout::class)->begin($this->data(), 'elements');
            $this->fail('Expected Elements configuration rejection.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }
    }

    public function test_malformed_elements_session_is_rejected(): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->andReturnUsing(fn () => $this->stripeSessionData(QuickPayment::firstOrFail(), ['amount_total' => 1]));
        try {
            app(QuickPaymentCheckout::class)->begin($this->data(), 'elements');
            $this->fail('Expected invalid Stripe session rejection.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(502, $exception->getStatusCode());
        }
    }

    public function test_checkout_ui_migration_can_run_twice_and_down_is_guarded(): void
    {
        $migration = require database_path('migrations/2026_12_24_130000_add_checkout_ui_to_quick_payments.php');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('quick_payments', 'checkout_ui'));
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('quick_payments', 'checkout_ui'));
    }

    public function test_group_metadata_is_sent_to_checkout_and_payment_intent_without_passports(): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()->withArgs(function ($payload) {
            foreach (['metadata', 'payment_intent_data.metadata'] as $path) {
                $metadata = data_get($payload, $path);
                $this->assertSame('2', $metadata['beneficiary_count']);
                $this->assertSame('Ana', $metadata['beneficiary_1_name']);
                $this->assertSame('ana@example.test', $metadata['beneficiary_1_email']);
                $this->assertSame('500', $metadata['beneficiary_1_amount_minor']);
                $this->assertArrayNotHasKey('beneficiary_1_passport', $metadata);
                $this->assertLessThanOrEqual(40, count($metadata));
                $this->assertStringNotContainsString('PASSPORT-SECRET', json_encode($metadata));
            }
            return true;
        })->andReturnUsing(fn () => $this->stripeSessionData(QuickPayment::firstOrFail()));

        $details = ['beneficiary_type' => 'group', 'beneficiaries' => [
            ['name' => 'Ana', 'email' => 'ana@example.test', 'passport' => 'PASSPORT-SECRET', 'amount_minor' => 500],
            ['name' => 'Luis', 'email' => 'luis@example.test', 'passport' => 'PASSPORT-SECRET-2', 'amount_minor' => 734],
        ]];
        app(QuickPaymentCheckout::class)->begin($this->data() + ['payment_details' => $details], 'elements');
    }

    public function test_cancel_expires_pending_elements_session_after_refresh_and_is_idempotent(): void
    {
        $payment = $this->newElementsPayment();
        $open = $this->stripeSessionData($payment, ['payment_status' => 'unpaid']);
        $expired = array_replace($open, ['status' => 'expired']);
        $this->mock(QuickPaymentStripeGateway::class)
            ->shouldReceive('retrieve')->once()->with($payment->checkout_session_id, true)->andReturn($open)
            ->shouldReceive('expire')->once()->with($payment->checkout_session_id, true)->andReturn($expired);
        $service = app(QuickPaymentCheckout::class);
        $this->assertSame('expired', $service->cancelElements($payment)->status);
        $this->assertSame('expired', $service->cancelElements($payment->fresh())->status);
    }

    public function test_cancel_never_expires_a_paid_session(): void
    {
        $payment = $this->newElementsPayment();
        $paid = $this->stripeSessionData($payment, ['status' => 'complete', 'payment_status' => 'paid',
            'payment_intent' => 'pi_fixture']);
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrieve')->once()->andReturn($paid)
            ->shouldNotReceive('expire');
        $this->assertSame('paid', app(QuickPaymentCheckout::class)->cancelElements($payment)->status);
    }

    public function test_elements_secret_must_match_session_prefix_and_current_mode(): void
    {
        $payment = $this->newElementsPayment();
        $wrongSecret = $this->stripeSessionData($payment, ['client_secret' => 'cs_test_other_secret_fake']);
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrieve')->once()->andReturn($wrongSecret);
        try {
            app(QuickPaymentCheckout::class)->elementsClientSecret($payment);
            $this->fail('Expected mismatched session secret rejection.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(502, $exception->getStatusCode());
        }
        config(['services.stripe.secret' => 'sk_live_fixture']);
        try {
            app(QuickPaymentCheckout::class)->elementsClientSecret($payment);
            $this->fail('Expected mode mismatch rejection.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }

    public function test_elements_gateway_pins_only_elements_requests_to_endive(): void
    {
        $original = (new \ReflectionProperty(\Stripe\ApiRequestor::class, '_httpClient'))->getValue();
        $transport = \Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $transport->shouldReceive('request')->times(4)->andReturnUsing(function ($method, $url, $headers, $params) {
            if (($params['ui_mode'] ?? null) === 'elements' || str_contains(parse_url($url, PHP_URL_PATH), '/expire') || str_ends_with(parse_url($url, PHP_URL_PATH), '/cs_test_version')) {
                $this->assertContains('Stripe-Version: 2026-09-30.endive', $headers);
            } else {
                $this->assertNotContains('Stripe-Version: 2026-09-30.endive', $headers);
            }
            if (str_ends_with(parse_url($url, PHP_URL_PATH), '/expire')) {
                $this->assertSame('post', strtolower($method));
                return [json_encode(['id' => 'cs_test_version', 'object' => 'checkout.session', 'status' => 'expired', 'livemode' => false]), 200, []];
            }
            if (str_ends_with(parse_url($url, PHP_URL_PATH), '/cs_test_version')) {
                $this->assertSame('get', strtolower($method));
                return [json_encode(['id' => 'cs_test_version', 'object' => 'checkout.session', 'status' => 'open', 'livemode' => false]), 200, []];
            }
            $this->assertSame('post', strtolower($method));
            if (! array_key_exists('ui_mode', $params)) {
                return [json_encode(['id' => 'cs_test_hosted', 'object' => 'checkout.session', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/pay/hosted']), 200, []];
            }
            $this->assertSame('elements', $params['ui_mode']);
            return [json_encode(['id' => 'cs_test_version', 'object' => 'checkout.session', 'ui_mode' => 'elements', 'status' => 'open', 'livemode' => false]), 200, []];
        });
        \Stripe\ApiRequestor::setHttpClient($transport);
        try {
            $gateway = new QuickPaymentStripeGateway();
            $gateway->create(['mode' => 'payment', 'ui_mode' => 'elements'], 'quick-payment:test');
            $gateway->retrieve('cs_test_version', true);
            $gateway->expire('cs_test_version', true);
            $gateway->create(['mode' => 'payment', 'success_url' => 'https://example.test/done'], 'quick-payment:hosted');
        } finally {
            \Stripe\ApiRequestor::setHttpClient($original);
        }
    }

    private function newElementsPayment(): QuickPayment
    {
        $payment = QuickPayment::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token_hash' => hash('sha256', (string) \Illuminate\Support\Str::uuid()),
            'payer_name' => 'Persona', 'payer_email' => 'persona@example.test', 'amount_minor' => 1234,
            'currency' => 'EUR', 'stripe_mode' => 'test', 'checkout_ui' => 'elements',
            'checkout_session_id' => 'cs_test_elements']);
        return $payment;
    }
}
