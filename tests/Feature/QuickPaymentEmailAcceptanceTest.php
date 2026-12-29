<?php
namespace Tests\Feature;

use App\Models\{QuickPayment, User};
use App\Services\{PublicRegistrationGuard, QuickPaymentCheckout, QuickPaymentStripeGateway};
use Illuminate\Support\Facades\{Bus, DB, Schema};
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__.'/QuickPaymentsTest.php';

class QuickPaymentEmailAcceptanceTest extends QuickPaymentsTest
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.key' => 'pk_test_fixture']);
        (require database_path('migrations/2026_12_24_130000_add_checkout_ui_to_quick_payments.php'))->up();
    }

    private function input(string $email): array
    {
        return ['request_key' => str_repeat('e', 64), 'payer_name' => 'Persona Pagadora',
            'payer_email' => $email, 'payment_concept' => 'Abono', 'amount' => '10.00'];
    }

    public function test_registration_email_exclusions_do_not_block_payments_from_unregistered_payers(): void
    {
        config(['registration_security.blocked_email_terms' => PublicRegistrationGuard::DEFAULT_EMAIL_TERMS,
            'registration_security.blocked_email_domains' => PublicRegistrationGuard::DEFAULT_EMAIL_DOMAINS]);
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->withArgs(fn ($payload) => $payload['customer_email'] === 'pagador@sefarvzla.com')
            ->andReturn(['id' => 'cs_test_email', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/pay/email']);
        $this->post(route('quick-payments.store'), $this->input('pagador@sefarvzla.com'))->assertRedirect();
        $this->assertSame('pagador@sefarvzla.com', QuickPayment::sole()->payer_email);
        $this->assertSame(0, DB::table('users')->count());
    }

    public static function payerEmailDomains(): array
    {
        return [['person@gmail.com'], ['person@outlook.com'], ['pagador@sefarvzla.com'],
            ['pagador@empresa.com'], ['person+pagos@outlook.com']];
    }

    public static function changedBeneficiaryDocuments(): array
    {
        return ['same passport and new email' => ['ORIGINAL-123'], 'new passport and new email' => ['NEW-456']];
    }

    #[DataProvider('changedBeneficiaryDocuments')]
    public function test_an_unverified_new_email_can_pay_and_be_linked_manually_without_changing_the_cos_account(string $passport): void
    {
        Bus::fake();
        config(['services.stripe.key' => 'pk_live_fixture', 'services.stripe.secret' => 'sk_live_fixture',
            'registration_security.email_verification_required' => true,
            'registration_security.blocked_email_terms' => PublicRegistrationGuard::DEFAULT_EMAIL_TERMS,
            'registration_security.blocked_email_domains' => PublicRegistrationGuard::DEFAULT_EMAIL_DOMAINS]);
        Schema::table('users', function ($table): void {
            $table->string('passport')->nullable();
            $table->timestamp('email_verified_at')->nullable();
        });
        $clientId = DB::table('users')->insertGetId(['name' => 'Persona Pagadora', 'email' => 'registered@outlook.com', 'passport' => 'ORIGINAL-123']);
        $client = User::findOrFail($clientId)->syncRoles('Cliente');
        $adminId = DB::table('users')->insertGetId(['name' => 'Administración', 'email' => 'finance@sefarvzla.com']);
        $admin = User::findOrFail($adminId)->syncRoles('Administrador');
        $input = $this->input('pagador@sefarvzla.com') + [
            'form_version' => 2, 'checkout_ui' => 'elements', 'beneficiary_type' => 'self',
            'beneficiary_passport' => $passport, 'payer_document' => $passport,
            'service_label' => 'Investigación genealógica', 'payment_kind' => 'installment',
        ];
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->withArgs(fn ($payload) => $payload['customer_email'] === 'pagador@sefarvzla.com')
            ->andReturnUsing(fn () => [
                'id' => 'cs_live_changedemail', 'object' => 'checkout.session', 'ui_mode' => 'elements',
                'status' => 'open', 'payment_status' => 'unpaid', 'livemode' => true,
                'client_secret' => 'cs_live_changedemail_secret_fixture', 'url' => null,
                'amount_total' => 1000, 'currency' => 'eur', 'client_reference_id' => QuickPayment::sole()->uuid,
                'metadata' => ['sefar_flow' => 'quick_payment', 'quick_payment' => QuickPayment::sole()->uuid],
            ]);
        $this->postJson(route('quick-payments.store'), $input)->assertOk()
            ->assertJsonPath('payer.email', 'pagador@sefarvzla.com');
        $payment = QuickPayment::sole();
        $session = [
            'id' => $payment->checkout_session_id, 'object' => 'checkout.session', 'status' => 'complete',
            'payment_status' => 'paid', 'livemode' => true, 'amount_total' => 1000, 'currency' => 'eur',
            'payment_intent' => 'pi_changedemail', 'client_reference_id' => $payment->uuid,
            'metadata' => ['sefar_flow' => 'quick_payment', 'quick_payment' => $payment->uuid],
        ];
        $checkout = app(QuickPaymentCheckout::class);
        $this->assertTrue($checkout->confirm($session));
        $payment->refresh();
        $this->assertSame('paid', $payment->status);
        $this->assertSame('needs_review', $payment->reconciliation_status);
        $this->assertNull($payment->matched_client_id);
        $this->assertSame($passport, data_get($payment->payment_details, 'beneficiary_passport'));
        $this->assertDatabaseCount('facturas', 0);

        $match = ['client_id' => $clientId, 'note' => 'Correo y documento indicados revisados por Administración.',
            'payment_concept' => $payment->receiptConcept()];
        $this->actingAs($admin)->post(route('quick-payments.admin.match', $payment), $match)->assertRedirect();
        $this->post(route('quick-payments.admin.match', $payment), $match)->assertRedirect();
        $this->assertTrue($checkout->confirm($session));
        $payment->refresh();
        $this->assertSame($clientId, (int) $payment->matched_client_id);
        $this->assertSame('completed', $payment->reconciliation_status);
        $this->assertSame('pagador@sefarvzla.com', $payment->payer_email);
        $this->assertSame('pagador@sefarvzla.com', data_get($payment->payment_details, 'beneficiary_email'));
        $this->assertSame('registered@outlook.com', $client->fresh()->email);
        $this->assertSame('ORIGINAL-123', $client->fresh()->passport);
        $this->assertNull($client->fresh()->email_verified_at);
        $this->assertDatabaseCount('quick_payments', 1);
        $this->assertDatabaseCount('facturas', 1);
        $this->assertDatabaseCount('compras', 1);
        $this->assertDatabaseCount('users', 2);
    }

    #[DataProvider('payerEmailDomains')]
    public function test_elements_accepts_unregistered_payer_and_beneficiary_emails(string $email): void
    {
        config(['registration_security.blocked_email_terms' => PublicRegistrationGuard::DEFAULT_EMAIL_TERMS,
            'registration_security.blocked_email_domains' => PublicRegistrationGuard::DEFAULT_EMAIL_DOMAINS]);
        $data = $this->input($email) + ['form_version' => 2, 'checkout_ui' => 'elements',
            'beneficiary_type' => 'other', 'beneficiary_name' => 'Otra Persona',
            'beneficiary_email' => 'beneficiario@sefaruniversal.com', 'beneficiary_passport' => 'DOC-1',
            'service_label' => 'Servicio', 'payment_kind' => 'full'];
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->withArgs(fn ($payload) => $payload['customer_email'] === $email)
            ->andReturnUsing(fn () => ['id' => 'cs_test_emailinline', 'object' => 'checkout.session',
                'ui_mode' => 'elements', 'status' => 'open', 'payment_status' => 'unpaid',
                'client_secret' => 'cs_test_emailinline_secret_fixture', 'url' => null, 'livemode' => false,
                'amount_total' => QuickPayment::sole()->amount_minor, 'currency' => 'eur',
                'client_reference_id' => QuickPayment::sole()->uuid,
                'metadata' => ['sefar_flow' => 'quick_payment', 'quick_payment' => QuickPayment::sole()->uuid]]);
        $this->postJson(route('quick-payments.store'), $data)->assertOk()
            ->assertJsonPath('status', 'pending')->assertJsonPath('payer.email', $email);
        $payment = QuickPayment::sole();
        $this->assertSame('DOC-1', data_get($payment->payment_details, 'beneficiary_passport'));
        $this->assertSame('beneficiario@sefaruniversal.com', data_get($payment->payment_details, 'beneficiary_email'));
        $this->assertDatabaseCount('users', 0);
    }

    public function test_legacy_payment_can_be_reposted_after_confirmation_without_losing_its_reference(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $input = $this->input('person@gmail.com');
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->andReturn(['id' => 'cs_test_reposted', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/pay/reposted']);
        $this->post(route('quick-payments.store'), $input)->assertRedirect();
        $payment = QuickPayment::sole();
        $this->assertTrue(app(\App\Services\QuickPaymentCheckout::class)->confirm([
            'id' => $payment->checkout_session_id, 'object' => 'checkout.session', 'status' => 'complete',
            'payment_status' => 'paid', 'payment_intent' => 'pi_reposted', 'livemode' => false,
            'amount_total' => 1000, 'currency' => 'eur', 'client_reference_id' => $payment->uuid,
            'metadata' => ['sefar_flow' => 'quick_payment', 'quick_payment' => $payment->uuid],
        ]));
        $this->post(route('quick-payments.store'), $input)->assertRedirect(route('quick-payments.status', $input['request_key']));
        $this->assertDatabaseCount('quick_payments', 1);
    }

    public function test_registration_guard_still_rejects_registration_excluded_email(): void
    {
        config(['registration_security.blocked_email_terms' => PublicRegistrationGuard::DEFAULT_EMAIL_TERMS,
            'registration_security.blocked_email_domains' => PublicRegistrationGuard::DEFAULT_EMAIL_DOMAINS]);
        try {
            app(PublicRegistrationGuard::class)->validate(['email' => 'person@sefarvzla.com'], [], 'email');
            $this->fail('Registration email exclusions should remain active.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }
    }

    public function test_invalid_email_is_still_rejected(): void
    {
        $this->post(route('quick-payments.store'), $this->input('correo-invalido'))->assertSessionHasErrors('payer_email');
        $this->assertDatabaseCount('quick_payments', 0);
    }

    public function test_payment_honeypot_is_still_rejected(): void
    {
        $this->post(route('quick-payments.store'), $this->input('payer@gmail.com') + ['website' => 'spam'])
            ->assertSessionHasErrors('website');
        $this->assertDatabaseCount('quick_payments', 0);
    }
}
