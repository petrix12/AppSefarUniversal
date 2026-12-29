<?php

namespace Tests\Feature;

use App\Mail\QuickPaymentReceived;
use App\Models\QuickPayment;
use App\Services\QuickPaymentAccounting;
use App\Services\QuickPaymentCheckout;
use App\Services\QuickPaymentStripeGateway;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__.'/QuickPaymentsTest.php';

class QuickPaymentAccountingTest extends QuickPaymentsTest
{
    private function accountingPayment(): QuickPayment
    {
        return QuickPayment::create([
            'uuid' => 'ff089cd9-c550-4932-9c65-e1558ad88218',
            'token_hash' => hash('sha256', 'accounting-fixture'),
            'payer_name' => 'Persona Pagadora', 'payer_email' => 'payer@example.test',
            'payment_concept' => 'Abono de cliente', 'amount_minor' => 195600,
            'currency' => 'EUR', 'stripe_mode' => 'test', 'status' => 'paid',
            'paid_at' => now(), 'payment_intent_id' => 'pi_accounting',
            'checkout_session_id' => 'cs_test_accounting',
            'payment_details' => [
                'payer_document' => 'PAYER-DOC-100', 'beneficiary_type' => 'group',
                'service_label' => 'Servicio genealógico', 'payment_kind' => 'installment',
                'quote_reference' => 'COT-2026-100',
                'beneficiaries' => [
                    ['name' => 'Persona Beneficiaria Uno', 'email' => 'one@example.test',
                        'passport' => 'PASSPORT-101', 'amount_minor' => 97800, 'process_phase' => 'Fase 2'],
                    ['name' => 'Persona Beneficiaria Dos', 'email' => 'two@example.test',
                        'passport' => 'PASSPORT-202', 'amount_minor' => 97800, 'process_phase' => 'Fase 3'],
                ],
                'stripe_accounting' => ['name' => 'Nombre de Checkout', 'email' => 'checkout@example.test',
                    'address' => ['line1' => 'Dirección anterior']],
            ],
        ]);
    }

    private function intent(QuickPayment $payment): array
    {
        return [
            'id' => $payment->payment_intent_id, 'object' => 'payment_intent',
            'status' => 'succeeded', 'livemode' => false, 'amount_received' => 195600,
            'currency' => 'eur', 'customer' => 'cus_accounting',
            'client_secret' => 'pi_accounting_secret_private',
            'metadata' => ['sefar_flow' => 'quick_payment', 'quick_payment' => $payment->uuid],
            'latest_charge' => [
                'id' => 'ch_accounting', 'object' => 'charge', 'payment_intent' => $payment->payment_intent_id,
                'paid' => true, 'livemode' => false, 'amount' => 195600, 'currency' => 'eur',
                'billing_details' => [
                    'name' => 'María Titular Ejemplo', 'email' => 'holder@example.test', 'phone' => 'private-phone',
                    'address' => ['line1' => 'Calle Ejemplo 456', 'line2' => 'Departamento 701',
                        'city' => 'Lima', 'state' => 'Lima', 'postal_code' => '15073', 'country' => 'PE',
                        'unrelated' => 'private-address-field'],
                ],
                'payment_method_details' => ['type' => 'card', 'card' => ['last4' => '8343',
                    'fingerprint' => 'private-fingerprint', 'exp_year' => 2030]],
                'receipt_url' => 'https://stripe.example.test/private-receipt',
            ],
        ];
    }

    private function realAccounting(): QuickPaymentAccounting
    {
        $this->app->forgetInstance(QuickPaymentAccounting::class);

        return app(QuickPaymentAccounting::class);
    }

    public function test_complete_notification_keeps_the_brand_and_every_accounting_field_and_sends_once(): void
    {
        Bus::fake();
        $payment = $this->accountingPayment();
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrievePaymentIntent')
            ->once()->with('pi_accounting', false)->andReturn($this->intent($payment));
        $this->realAccounting();
        $checkout = app(QuickPaymentCheckout::class);
        $checkout->notify($payment->id);
        $payment->refresh();

        $this->assertNotNull($payment->notification_sent_at);
        $this->assertFalse($payment->notification_failed);
        Mail::assertSent(QuickPaymentReceived::class, fn ($mail) => $mail->hasTo('contabilidad@sefarvzla.com'));
        $html = (new QuickPaymentReceived($payment))->render();
        foreach ([
            'img/logo2.png', 'alt="Sefar Universal"', 'STRIPE (TARJETA)', 'Persona Pagadora',
            'payer@example.test', 'PAYER-DOC-100', 'Servicio genealógico', 'Abono de cliente', 'Abono o cuota',
            'COT-2026-100', 'Persona Beneficiaria Uno', 'Persona Beneficiaria Dos', 'PASSPORT-101', 'PASSPORT-202',
            'one@example.test', 'two@example.test', '978', 'Fase 2', 'Fase 3', '1.956', 'EUR',
            'pi_accounting', 'cus_accounting', 'María Titular Ejemplo', 'holder@example.test', '8343',
            'Calle Ejemplo 456', 'Departamento 701', 'Lima', '15073', 'PE', $payment->uuid,
            'Documento de identidad del pagador', 'Fase del proceso', 'Importe total', 'Fecha del pago',
            'Nombre y apellidos del titular', 'Últimos 4 dígitos de la tarjeta', 'Dirección de facturación',
            'Calle (línea 1)', 'Calle (línea 2)', 'Ciudad', 'Estado / Provincia', 'Código postal', 'País',
        ] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $stored = json_encode($payment->payment_details);
        foreach (['private-phone', 'private-fingerprint', 'exp_year', 'secret_private', 'private-receipt', 'private-address-field'] as $private) {
            $this->assertStringNotContainsString($private, $stored);
            $this->assertStringNotContainsString($private, $html);
        }
        $this->assertStringNotContainsString('Calle Ejemplo', $payment->getRawOriginal('payment_details'));
        $this->assertStringNotContainsString('8343', $payment->getRawOriginal('payment_details'));
        $this->assertArrayNotHasKey('payment_details', $payment->toArray());

        $checkout->notify($payment->id);
        Mail::assertSent(QuickPaymentReceived::class, 1);
        $this->assertDatabaseCount('quick_payments', 1);
        $this->assertDatabaseCount('facturas', 0);
    }

    public function test_stripe_failure_defers_the_email_and_retries_without_losing_the_payment(): void
    {
        $payment = $this->accountingPayment();
        $intent = $this->intent($payment);
        $attempt = 0;
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrievePaymentIntent')->twice()
            ->andReturnUsing(function () use (&$attempt, $intent): array {
                if (++$attempt === 1) {
                    throw new \RuntimeException('Stripe unavailable');
                }

                return $intent;
            });
        $this->realAccounting();
        $checkout = app(QuickPaymentCheckout::class);
        $checkout->notify($payment->id);

        $payment->refresh();
        $this->assertSame('paid', $payment->status);
        $this->assertTrue($payment->notification_failed);
        $this->assertNull($payment->notification_sent_at);
        $this->assertNull($payment->notification_leased_until);
        Mail::assertNothingSent();

        $checkout->notify($payment->id);
        $this->assertNotNull($payment->fresh()->notification_sent_at);
        $this->assertFalse($payment->fresh()->notification_failed);
        Mail::assertSent(QuickPaymentReceived::class, 1);
        $this->assertDatabaseCount('facturas', 0);
    }

    public static function unrelatedStripeData(): array
    {
        return [
            'intent ID' => [['id' => 'pi_unrelated']],
            'intent mode' => [['livemode' => true]],
            'intent status' => [['status' => 'processing']],
            'received amount' => [['amount_received' => 100]],
            'currency' => [['currency' => 'usd']],
            'flow' => [['metadata' => ['sefar_flow' => 'another_flow']]],
            'reference' => [['metadata' => ['quick_payment' => 'other-payment']]],
            'charge not expanded' => [['latest_charge' => 'ch_accounting']],
            'charge association' => [['latest_charge' => ['payment_intent' => 'pi_unrelated']]],
            'unpaid charge' => [['latest_charge' => ['paid' => false]]],
            'charge mode' => [['latest_charge' => ['livemode' => true]]],
            'charge amount' => [['latest_charge' => ['amount' => 100]]],
            'charge currency' => [['latest_charge' => ['currency' => 'usd']]],
        ];
    }

    #[DataProvider('unrelatedStripeData')]
    public function test_unrelated_stripe_details_never_reach_accounting(array $changes): void
    {
        $payment = $this->accountingPayment();
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrievePaymentIntent')->once()
            ->andReturn(array_replace_recursive($this->intent($payment), $changes));
        $this->realAccounting();
        app(QuickPaymentCheckout::class)->notify($payment->id);

        $payment->refresh();
        $this->assertSame('paid', $payment->status);
        $this->assertTrue($payment->notification_failed);
        $this->assertNull($payment->notification_sent_at);
        $this->assertNull(data_get($payment->payment_details, 'stripe_accounting.card_last4'));
        Mail::assertNothingSent();
    }

    public function test_smtp_retry_reuses_verified_details_without_another_stripe_request(): void
    {
        $payment = $this->accountingPayment();
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrievePaymentIntent')->once()
            ->andReturn($this->intent($payment));
        $this->realAccounting();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP unavailable'));
        $checkout = app(QuickPaymentCheckout::class);
        $checkout->notify($payment->id);
        $this->assertTrue($payment->fresh()->notification_failed);
        $this->assertNotNull(data_get($payment->fresh()->payment_details, 'stripe_accounting.retrieved_at'));

        Mail::swap(new \Illuminate\Mail\MailManager(app()));
        Mail::fake();
        $checkout->notify($payment->id);
        Mail::assertSent(QuickPaymentReceived::class, 1);
        $this->assertNotNull($payment->fresh()->notification_sent_at);
    }

    public function test_old_payments_keep_all_labels_and_do_not_invent_missing_beneficiaries_or_card_data(): void
    {
        $payment = $this->accountingPayment();
        $payment->payment_details = null;
        $payment->payer_name = '<script>alert("payer")</script>';
        $html = (new QuickPaymentReceived($payment))->render();

        foreach (['img/logo2.png', 'Documento de identidad del pagador', 'No registrado', 'Fase del proceso',
            'Beneficiarios no registrados', 'Últimos 4 dígitos', 'Dirección de facturación',
            'Calle (línea 1)', 'Calle (línea 2)', 'Código postal', 'No disponibles en Stripe'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('8343', $html);
    }

    public function test_gateway_expands_the_charge_using_the_same_elements_api_version(): void
    {
        $original = (new \ReflectionProperty(\Stripe\ApiRequestor::class, '_httpClient'))->getValue();
        $transport = \Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $transport->shouldReceive('request')->once()->andReturnUsing(function ($method, $url, $headers, $params): array {
            $this->assertSame('get', strtolower($method));
            $this->assertSame('/v1/payment_intents/pi_accounting', parse_url($url, PHP_URL_PATH));
            $this->assertSame(['latest_charge'], $params['expand']);
            $this->assertContains('Stripe-Version: 2026-09-30.endive', $headers);

            return [json_encode(['id' => 'pi_accounting', 'object' => 'payment_intent']), 200, []];
        });
        \Stripe\ApiRequestor::setHttpClient($transport);
        try {
            $result = (new QuickPaymentStripeGateway)->retrievePaymentIntent('pi_accounting', true);
            $this->assertSame('pi_accounting', $result['id']);
        } finally {
            \Stripe\ApiRequestor::setHttpClient($original);
        }
    }

    public function test_legacy_schema_can_confirm_and_notify_a_hosted_payment_without_the_details_column(): void
    {
        Bus::fake();
        $payment = $this->accountingPayment();
        $payment->update(['status' => 'pending', 'payment_intent_id' => null]);
        \Illuminate\Support\Facades\Schema::table('quick_payments', fn ($table) => $table->dropColumn('payment_details'));
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('retrievePaymentIntent');
        $this->realAccounting();
        $checkout = app(QuickPaymentCheckout::class);
        $this->assertTrue($checkout->confirm([
            'id' => $payment->checkout_session_id, 'object' => 'checkout.session',
            'status' => 'complete', 'payment_status' => 'paid', 'livemode' => false,
            'amount_total' => 195600, 'currency' => 'eur', 'payment_intent' => 'pi_accounting',
            'client_reference_id' => $payment->uuid,
            'metadata' => ['sefar_flow' => 'quick_payment', 'quick_payment' => $payment->uuid],
        ]));
        $checkout->notify($payment->id);

        $payment->refresh();
        $this->assertSame('paid', $payment->status);
        $this->assertNotNull($payment->notification_sent_at);
        Mail::assertSent(QuickPaymentReceived::class, 1);
    }
}
