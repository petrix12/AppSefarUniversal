<?php

namespace Tests\Feature;

use App\Models\{QuickPayment, User};
use App\Services\QuickPaymentStripeGateway;
use Illuminate\Support\Facades\{DB, Http, Mail, Schema};
use Illuminate\Database\Schema\Blueprint;

require_once __DIR__.'/QuickPaymentDetailsTest.php';

class QuickPaymentElementsHttpTest extends QuickPaymentDetailsTest
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.key' => 'pk_test_fixture']);
        (require database_path('migrations/2026_12_24_130000_add_checkout_ui_to_quick_payments.php'))->up();
        (require database_path('migrations/2026_12_24_140000_create_quick_payment_allocations.php'))->up();
    }

    private function formData(): array
    {
        return ['request_key' => str_repeat('c',64), 'form_version' => 2, 'checkout_ui' => 'elements',
            'payer_name' => 'Persona pagadora', 'payer_email' => 'payer@example.test', 'amount' => '100.00',
            'beneficiary_type' => 'self', 'beneficiary_passport' => 'DOC-123',
            'service_label' => 'Auditoría', 'payment_kind' => 'full'];
    }

    private function sessionData(QuickPayment $payment, array $overrides = []): array
    {
        return array_replace(['id' => 'cs_test_inline', 'object' => 'checkout.session', 'ui_mode' => 'elements', 'status' => 'open',
            'payment_status' => 'unpaid', 'client_secret' => 'cs_test_inline_secret_fixture', 'url' => null, 'livemode' => false,
            'amount_total' => $payment->amount_minor, 'currency' => 'eur', 'client_reference_id' => $payment->uuid,
            'metadata' => ['sefar_flow' => 'quick_payment', 'quick_payment' => $payment->uuid]], $overrides);
    }

    private function prepare(): QuickPayment
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->andReturnUsing(fn () => $this->sessionData(QuickPayment::sole()));
        $this->postJson(route('quick-payments.store'), $this->formData())->assertOk()
            ->assertJsonPath('client_secret', 'cs_test_inline_secret_fixture')
            ->assertJsonPath('payer.name', 'Persona pagadora')->assertJsonPath('status', 'pending')
            ->assertDontSee('sk_test_fixture');
        return QuickPayment::sole();
    }

    public function test_form_mounts_stripe_without_own_card_inputs_or_redundant_concept(): void
    {
        $response = $this->get(route('quick-payments.create'))->assertOk()
            ->assertSee('https://js.stripe.com/endive/stripe.js', false)->assertSee('stripe-payment-element')
            ->assertSee('data-stripe-key="pk_test_fixture"', false)->assertSee('Estoy pagando para varias personas')
            ->assertSee('name="payer_document"', false)
            ->assertSee('PAGO CON TARJETA DE DEBITO/CREDITO')
            ->assertDontSee('Tarjeta / Google Pay (Stripe)')
            ->assertDontSee('name="process_phase"', false)->assertDontSee('name="quote_reference"', false)
            ->assertSee('stripe-billing-address-element')->assertSee('Titular y dirección de facturación')
            ->assertSee('stripe-express-checkout-element')->assertSee('stripe-wallet-status')
            ->assertDontSee('name="card_number"', false)->assertDontSee('name="cvc"', false)
            ->assertDontSee('name="payment_concept"', false)->assertDontSee('sk_test_fixture');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_session_is_returned_privately_and_can_be_resumed_without_creating_another_charge(): void
    {
        $payment = $this->prepare();
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrieve')->with('cs_test_inline', true)
            ->andReturn($this->sessionData($payment));
        $response = $this->getJson(route('quick-payments.session', str_repeat('c',64)))->assertOk()
            ->assertJsonPath('client_secret', 'cs_test_inline_secret_fixture');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->getJson(route('quick-payments.session', str_repeat('d',64)))->assertNotFound();
        $this->assertDatabaseCount('quick_payments', 1);
        $this->assertStringNotContainsString('secret_fixture', json_encode(DB::table('quick_payments')->sole()));
    }

    public function test_browser_success_claim_is_ignored_until_stripe_confirms_the_payment(): void
    {
        $payment = $this->prepare();
        $gateway = $this->mock(QuickPaymentStripeGateway::class);
        $gateway->shouldReceive('retrieve')->with('cs_test_inline',true)->once()->andReturn($this->sessionData($payment));
        $this->getJson(route('quick-payments.state',str_repeat('c',64)).'?paid=1')->assertOk()->assertJsonPath('status','pending');
        $gateway->shouldReceive('retrieve')->with('cs_test_inline',true)->once()->andReturn($this->sessionData($payment,
            ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_inline']));
        $this->getJson(route('quick-payments.state',str_repeat('c',64)))->assertOk()->assertJsonPath('status','paid');
        $this->assertDatabaseCount('facturas',0); // Test-mode payments never create real COS receipts.
    }

    public function test_retry_after_stripe_completed_does_not_request_another_secret_or_charge(): void
    {
        $payment = $this->prepare();
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrieve')->with('cs_test_inline',true)->once()
            ->andReturn($this->sessionData($payment, ['status'=>'complete', 'payment_status'=>'paid', 'payment_intent'=>'pi_completedretry']));
        $this->postJson(route('quick-payments.store'), $this->formData())->assertOk()
            ->assertJsonPath('status','paid')->assertJsonPath('client_secret',null);
        $this->assertDatabaseCount('quick_payments',1);
    }

    public function test_reposting_a_confirmed_payment_preserves_accounting_data_without_another_charge(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $payment = $this->prepare();
        $this->assertTrue(app(\App\Services\QuickPaymentCheckout::class)->confirm($this->sessionData($payment, [
            'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_repost',
            'customer_details' => ['name' => 'Titular confirmado', 'email' => 'billing@example.test'],
        ])));
        $this->postJson(route('quick-payments.store'), $this->formData())->assertOk()
            ->assertJsonPath('status', 'paid')->assertJsonPath('client_secret', null);
        $this->assertSame('Titular confirmado', data_get($payment->fresh()->payment_details, 'stripe_accounting.name'));
        $this->postJson(route('quick-payments.store'), array_replace($this->formData(), ['beneficiary_passport' => 'OTHER']))
            ->assertConflict();
        $this->assertDatabaseCount('quick_payments', 1);
        $this->assertDatabaseCount('facturas', 0);
    }

    public function test_elements_cannot_bypass_required_beneficiary_fields_using_a_legacy_submission(): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('create');
        $this->postJson(route('quick-payments.store'), ['checkout_ui'=>'elements', 'request_key'=>str_repeat('c',64),
            'payer_name'=>'Persona', 'payer_email'=>'payer@example.test', 'payment_concept'=>'Pago', 'amount'=>'100.00'])
            ->assertUnprocessable()->assertJsonValidationErrors('form_version');
        $this->assertDatabaseCount('quick_payments',0);
    }

    public function test_raw_card_data_is_rejected_before_captcha_or_validation_can_flash_it(): void
    {
        config(['registration_security.turnstile.enabled' => true]);
        $this->post(route('quick-payments.store'), ['card_number' => '4242424242424242', 'cvc' => '123'])
            ->assertUnprocessable()->assertSessionMissing('_old_input.card_number')->assertSessionMissing('_old_input.cvc');
        $this->post(route('quick-payments.store'), ['beneficiaries' => [['card_number' => '4242424242424242']]])
            ->assertUnprocessable()->assertSessionMissing('_old_input');
        $this->assertDatabaseCount('quick_payments',0);
        Http::assertNothingSent();
    }

    public function test_authenticated_capability_requests_do_not_leave_the_token_in_request_audits(): void
    {
        $payment = $this->prepare();
        $this->artisan('migrate',['--path'=>'database/migrations/2026_04_14_084509_create_request_audits_table.php'])->assertSuccessful();
        $id = DB::table('users')->insertGetId(['name'=>'Persona','email'=>'staff@example.test']);
        $user=User::findOrFail($id)->syncRoles('Administrador');
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrieve')->with('cs_test_inline',true)->andReturn($this->sessionData($payment));
        $this->actingAs($user)->getJson(route('quick-payments.state',str_repeat('c',64)))->assertOk();
        $this->getJson(route('quick-payments.session',str_repeat('c',64)))->assertOk();
        $this->assertDatabaseCount('request_audits',0);
    }

    public function test_group_form_rejects_duplicate_identities_and_incorrect_totals_before_stripe(): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('create');
        $data=$this->formData(); $data['beneficiary_type']='group'; unset($data['beneficiary_passport']);
        $data['beneficiaries']=[['name'=>'Una Persona','email'=>'one@example.test','passport'=>'ONE','amount'=>'30.00'],
            ['name'=>'Otra Persona','email'=>'two@example.test','passport'=>'TWO','amount'=>'69.00']];
        $this->postJson(route('quick-payments.store'),$data)->assertUnprocessable()->assertJsonValidationErrors('beneficiaries');
        $data['beneficiaries'][1]=array_replace($data['beneficiaries'][0],['amount'=>'70.00']);
        $this->postJson(route('quick-payments.store'),$data)->assertUnprocessable()->assertJsonValidationErrors('beneficiaries');
        $this->assertDatabaseCount('quick_payments',0);
    }

    public function test_accounting_document_and_phase_are_encrypted_and_do_not_reach_stripe_metadata_or_browser_responses(): void
    {
        $input = $this->formData() + ['payer_document' => ' payer-doc-123 ', 'process_phase' => ' Fase de expediente '];
        $gateway = $this->mock(QuickPaymentStripeGateway::class);
        $gateway->shouldReceive('create')->once()->withArgs(function (array $payload): bool {
            $this->assertSame('required', $payload['billing_address_collection']);
            $this->assertSame('always', $payload['customer_creation']);
            $this->assertFalse(data_get($payload, 'phone_number_collection.enabled', false));
            $this->assertStringNotContainsString('PAYER-DOC', json_encode($payload));
            $this->assertStringNotContainsString('Fase de expediente', json_encode($payload));

            return true;
        })->andReturnUsing(fn () => $this->sessionData(QuickPayment::sole()));
        $this->postJson(route('quick-payments.store'), $input)->assertOk()
            ->assertDontSee('PAYER-DOC')->assertDontSee('Fase de expediente');
        $payment = QuickPayment::sole();
        $this->assertSame('PAYER-DOC-123', data_get($payment->payment_details, 'payer_document'));
        $this->assertSame('Fase de expediente', data_get($payment->payment_details, 'process_phase'));
        $this->assertStringNotContainsString('PAYER-DOC-123', $payment->getRawOriginal('payment_details'));
        $this->assertStringNotContainsString('Fase de expediente', $payment->getRawOriginal('payment_details'));

        $gateway->shouldReceive('retrieve')->with('cs_test_inline', true)
            ->andReturn($this->sessionData($payment));
        $this->postJson(route('quick-payments.store'), $input)->assertOk();
        $this->postJson(route('quick-payments.store'), array_replace($input, ['payer_document' => 'OTHER']))->assertConflict();
        $this->assertDatabaseCount('quick_payments', 1);
    }

    public function test_group_phases_keep_their_own_beneficiary_when_input_indices_are_sparse(): void
    {
        $input = array_replace($this->formData(), [
            'beneficiary_type' => 'group', 'payer_document' => 'GROUP-PAYER',
            'beneficiaries' => [
                3 => ['name' => 'Persona Una', 'email' => 'one@example.test', 'passport' => 'ONE',
                    'amount' => '40.00', 'process_phase' => ' Fase de estudio '],
                7 => ['name' => 'Persona Dos', 'email' => 'two@example.test', 'passport' => 'TWO',
                    'amount' => '60.00', 'process_phase' => ''],
            ],
        ]);
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->withArgs(function (array $payload): bool {
                $this->assertSame('2', $payload['metadata']['beneficiary_count']);
                $this->assertStringNotContainsString('GROUP-PAYER', json_encode($payload));
                $this->assertStringNotContainsString('Fase de estudio', json_encode($payload));

                return true;
            })->andReturnUsing(fn () => $this->sessionData(QuickPayment::sole()));
        $this->postJson(route('quick-payments.store'), $input)->assertOk();
        $details = QuickPayment::sole()->payment_details;
        $this->assertSame('GROUP-PAYER', $details['payer_document']);
        $this->assertSame('Fase de estudio', $details['beneficiaries'][0]['process_phase']);
        $this->assertArrayNotHasKey('process_phase', $details['beneficiaries'][1]);
    }

    public function test_present_but_empty_document_and_invalid_accounting_fields_are_rejected_before_stripe(): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('create');
        foreach ([
            ['payer_document' => ''], ['payer_document' => '   '],
            ['payer_document' => '<b>DOC</b>'], ['payer_document' => str_repeat('A', 101)],
            ['process_phase' => '<b>Fase</b>'], ['process_phase' => str_repeat('A', 101)],
        ] as $invalid) {
            $this->postJson(route('quick-payments.store'), array_replace($this->formData(), $invalid))
                ->assertUnprocessable()->assertJsonValidationErrors(array_keys($invalid));
        }
        $this->assertDatabaseCount('quick_payments', 0);
    }

    public function test_card_session_cancellation_is_server_verified_before_generating_another_attempt(): void
    {
        $payment=$this->prepare();
        $gateway=$this->mock(QuickPaymentStripeGateway::class);
        $gateway->shouldReceive('retrieve')->with('cs_test_inline',true)->once()->andReturn($this->sessionData($payment));
        $gateway->shouldReceive('expire')->with('cs_test_inline',true)->once()->andReturn($this->sessionData($payment,['status'=>'expired']));
        $response=$this->postJson(route('quick-payments.cancel',str_repeat('c',64)))->assertOk()->assertJsonPath('status','expired');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/',$response->json('request_key'));
        $this->assertDatabaseCount('quick_payments',1);
    }

    public function test_one_confirmed_group_charge_creates_each_beneficiary_receipt_and_monday_queue_once(): void
    {
        config(['services.stripe.secret' => 'sk_live_fixture', 'services.stripe.key' => 'pk_live_fixture']);
        $firstId = DB::table('users')->insertGetId(['name' => 'Primera Persona', 'email' => 'first@example.test', 'passport' => 'FIRST']);
        $secondId = DB::table('users')->insertGetId(['name' => 'Segunda Persona', 'email' => 'second@example.test', 'passport' => 'SECOND']);
        User::findOrFail($firstId)->syncRoles('Cliente'); User::findOrFail($secondId)->syncRoles('Cliente');
        $input = $this->formData(); $input['beneficiary_type'] = 'group'; unset($input['beneficiary_passport']);
        $input['beneficiaries'] = [
            ['name' => 'Primera Persona', 'email' => 'first@example.test', 'passport' => 'FIRST', 'amount' => '30.01'],
            ['name' => 'Segunda Persona', 'email' => 'second@example.test', 'passport' => 'SECOND', 'amount' => '69.99'],
        ];
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()->andReturnUsing(fn () =>
            $this->sessionData(QuickPayment::sole(), ['livemode' => true]));
        $this->postJson(route('quick-payments.store'), $input)->assertOk()->assertJsonPath('status', 'pending');
        $payment = QuickPayment::sole();
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrieve')->with('cs_test_inline', true)->once()
            ->andReturn($this->sessionData($payment, ['livemode' => true, 'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_groupinline']));
        $this->getJson(route('quick-payments.state', str_repeat('c',64)))->assertOk()->assertJsonPath('status','paid');
        $this->getJson(route('quick-payments.state', str_repeat('c',64)))->assertOk()->assertJsonPath('status','paid');
        $this->assertDatabaseCount('quick_payments',1); $this->assertDatabaseCount('facturas',2); $this->assertDatabaseCount('compras',2);
        $this->assertSame(100.0, (float) DB::table('compras')->sum('monto'));
        $this->assertNull($payment->fresh()->matched_client_id); $this->assertNull($payment->fresh()->factura_id);
        $this->assertSame('completed', $payment->fresh()->reconciliation_status);
        foreach (\App\Models\Compras::all() as $receipt) {
            $this->assertSame('pending', data_get($receipt->metadata, 'crm_payment_sync.providers.monday.status'));
        }
        $id = DB::table('users')->insertGetId(['name' => 'Administración', 'email' => 'admin@example.test']);
        $admin = User::findOrFail($id)->syncRoles('Administrador');
        $this->actingAs($admin)->post(route('quick-payments.admin.match',$payment), ['client_id' => $firstId, 'note' => 'No parent', 'payment_concept' => 'Total'])
            ->assertConflict();
        $csv = $this->get(route('quick-payments.admin.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Primera Persona', $csv); $this->assertStringNotContainsString('FIRST', $csv);
        $this->assertDatabaseCount('facturas',2);
    }
}
