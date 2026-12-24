<?php

namespace Tests\Feature;

use App\Models\{QuickPayment, User};
use App\Services\{QuickPaymentCheckout, QuickPaymentStripeGateway};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Auth, DB, Mail, Schema};
use Spatie\Permission\Models\Role;

require_once __DIR__.'/QuickPaymentsTest.php';

class QuickPaymentDetailsTest extends QuickPaymentsTest
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('users', function (Blueprint $table): void {
            $table->string('passport')->nullable();
        });
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php',
            'database/migrations/2026_08_20_120000_add_expires_at_to_personal_access_tokens_table_if_missing.php',
        ]])->assertSuccessful();
    }

    private function submission(array $overrides = []): array
    {
        return array_replace([
            'form_version' => 2, 'request_key' => str_repeat('b', 64),
            'payer_name' => 'Persona pagadora', 'payer_email' => 'payer@example.test',
            'beneficiary_type' => 'other', 'beneficiary_name' => 'Persona representada',
            'beneficiary_email' => 'client@example.test', 'beneficiary_passport' => 'DOC-123',
            'service_label' => 'Auditoría de expediente', 'payment_kind' => 'installment',
            'quote_reference' => 'COT-2026-12', 'payment_concept' => 'Abono del 30%', 'amount' => '599.00',
        ], $overrides);
    }

    private function person(string $role, string $email = 'client@example.test', string $passport = 'DOC-123'): User
    {
        $id = DB::table('users')->insertGetId(['name' => 'Persona representada', 'email' => $email, 'passport' => $passport]);
        return User::findOrFail($id)->syncRoles($role);
    }

    private function gateway(bool $live = false): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->withArgs(function ($data) {
                $metadata = $data['metadata'];
                $this->assertSame('Auditoría de expediente', $metadata['service_label']);
                $this->assertSame('client@example.test', $metadata['beneficiary_email']);
                $this->assertSame('Abono del 30%', $metadata['payment_concept']);
                $this->assertSame($metadata, $data['payment_intent_data']['metadata']);
                $this->assertStringNotContainsString('DOC-123', json_encode($data));
                return true;
            })->andReturn(['id' => $live ? 'cs_live_details' : 'cs_test_details', 'livemode' => $live,
                'url' => 'https://checkout.stripe.com/c/pay/details']);
    }

    public function test_beneficiary_details_are_encrypted_and_preserved_in_stripe_without_the_document(): void
    {
        $this->gateway();
        $this->post(route('quick-payments.store'), $this->submission())->assertRedirect('https://checkout.stripe.com/c/pay/details');
        $payment = QuickPayment::sole();
        $this->assertSame('DOC-123', data_get($payment->payment_details, 'beneficiary_passport'));
        $this->assertStringNotContainsString('DOC-123', $payment->getRawOriginal('payment_details'));
        $this->assertArrayNotHasKey('payment_details', $payment->toArray());
        $this->post(route('quick-payments.store'), $this->submission(['beneficiary_passport' => 'OTHER']))->assertConflict();
        $this->assertDatabaseCount('quick_payments', 1);
    }

    public function test_current_form_requires_beneficiary_service_and_payment_kind_and_keeps_self_identity(): void
    {
        $input = $this->submission();
        unset($input['beneficiary_passport'], $input['service_label'], $input['payment_kind']);
        $this->post(route('quick-payments.store'), $input)->assertSessionHasErrors(['beneficiary_passport', 'service_label', 'payment_kind']);
        $this->assertDatabaseCount('quick_payments', 0);
        $this->get(route('quick-payments.create'))->assertSee('Para quién', false)->assertSee('beneficiary_passport', false)
            ->assertDontSee('name="payment_concept"', false);
    }

    public function test_payment_description_is_generated_without_asking_for_a_redundant_concept(): void
    {
        $input = $this->submission();
        unset($input['payment_concept']);
        $expected = 'Auditoría de expediente · Abono · Referencia: COT-2026-12';
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()
            ->withArgs(function ($data) use ($expected): bool {
                $this->assertSame($expected, $data['metadata']['payment_concept']);
                $this->assertSame($expected, $data['payment_intent_data']['metadata']['payment_concept']);
                $this->assertSame($expected, $data['line_items'][0]['price_data']['product_data']['description']);
                return true;
            })->andReturn(['id' => 'cs_test_generated', 'livemode' => false, 'url' => 'https://checkout.stripe.com/c/pay/generated']);
        $this->post(route('quick-payments.store'), $input)->assertRedirect('https://checkout.stripe.com/c/pay/generated');
        $payment = QuickPayment::sole();
        $this->assertSame($expected, $payment->payment_concept);
        $this->assertSame($expected, $payment->receiptConcept());
        // Reposting the same form keeps the Checkout session and description unchanged.
        $this->post(route('quick-payments.store'), $input)->assertRedirect('https://checkout.stripe.com/c/pay/generated');
        $this->assertDatabaseCount('quick_payments', 1);
    }

    public function test_verified_live_webhook_creates_one_receipt_for_the_beneficiary_and_not_the_payer(): void
    {
        config(['services.stripe.secret' => 'sk_live_fixture']);
        $client = $this->person('Cliente');
        $payer = $this->person('Cliente', 'payer@example.test', 'PAYER-999');
        $this->gateway(true);
        $this->post(route('quick-payments.store'), $this->submission())->assertRedirect();
        $payment = QuickPayment::sole();
        $session = ['id' => $payment->checkout_session_id, 'object' => 'checkout.session', 'status' => 'complete',
            'payment_status' => 'paid', 'livemode' => true, 'amount_total' => 59900, 'currency' => 'eur',
            'payment_intent' => 'pi_details', 'client_reference_id' => $payment->uuid,
            'metadata' => ['sefar_flow' => 'quick_payment', 'quick_payment' => $payment->uuid]];
        $json = json_encode(['id' => 'evt_details', 'object' => 'event', 'type' => 'checkout.session.completed',
            'livemode' => true, 'data' => ['object' => $session]]);
        $time = time();
        $signature = 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$json, 'whsec_test');
        foreach ([1, 2] as $retry) {
            $this->call('POST', route('quick-payments.webhook'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature], $json)->assertOk();
        }
        $payment->refresh();
        $this->assertSame($client->id, (int) $payment->matched_client_id);
        $this->assertNotEquals($payer->id, $payment->matched_client_id);
        $this->assertSame('completed', $payment->reconciliation_status);
        $this->assertDatabaseCount('facturas', 1);
        $this->assertDatabaseCount('compras', 1);
        $receipt = DB::table('compras')->sole();
        $this->assertSame($client->id, (int) $receipt->id_user);
        $this->assertStringContainsString('Auditoría de expediente', $receipt->descripcion);
        $this->assertStringContainsString('Abono', $receipt->descripcion);
        $this->assertNotNull($payment->notification_sent_at);
        $this->assertSame('pending', data_get(json_decode($receipt->metadata, true), 'crm_payment_sync.providers.monday.status'));
    }

    public function test_api_requires_an_internal_bearer_token_and_exports_only_explicit_payment_data(): void
    {
        $this->getJson(route('api.quick-payments.index'))->assertUnauthorized();
        $admin = $this->person('Administrador', 'finance@example.test');
        $token = $admin->createToken('finance-read', ['payments:read'])->plainTextToken;
        $payment = QuickPayment::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token_hash' => hash('sha256', 'details'),
            'payer_name' => '=DANGEROUS()', 'payer_email' => 'payer@example.test', 'payment_concept' => 'Abono del 30%',
            'amount_minor' => 59900, 'currency' => 'EUR', 'stripe_mode' => 'test', 'status' => 'paid', 'paid_at' => now(),
            'payment_details' => ['beneficiary_name' => 'Persona representada', 'beneficiary_email' => 'client@example.test',
                'beneficiary_passport' => 'PRIVATE-PASSPORT', 'service_label' => 'Auditoría'],
        ]);
        $response = $this->withToken($token)->getJson(route('api.quick-payments.index'))->assertOk()
            ->assertHeader('Cache-Control')->assertJsonPath('data.0.concept', 'Abono del 30%');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('PRIVATE-PASSPORT', $response->getContent());
        $this->assertArrayNotHasKey('token_hash', $response->json('data.0'));
        $csv = $this->actingAs($admin)->get(route('quick-payments.admin.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=DANGEROUS()", $csv);
    }

    public function test_api_rejects_insufficient_abilities_and_clients_even_with_payment_permission(): void
    {
        $client = $this->person('Cliente');
        $client->givePermissionTo('admin.payments');
        $token = $client->createToken('client', ['payments:read'])->plainTextToken;
        $this->withToken($token)->getJson(route('api.quick-payments.index'))->assertForbidden();
        Auth::forgetGuards();
        $admin = $this->person('Administrador', 'finance@example.test');
        $token = $admin->createToken('wrong-ability', ['other:read'])->plainTextToken;
        $this->withToken($token)->getJson(route('api.quick-payments.index'))->assertForbidden();
    }

    public function test_staff_without_block_review_permission_cannot_export_unmatched_or_blocked_identities(): void
    {
        Schema::create('user_access_blocks', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('reason')->nullable();
        });
        $staff = $this->person('Empleado', 'finance@example.test')->givePermissionTo('admin.payments');
        $visible = $this->person('Cliente', 'visible@example.test', 'VISIBLE');
        $blocked = $this->person('Cliente', 'blocked@example.test', 'BLOCKED');
        DB::table('user_access_blocks')->insert(['user_id' => $blocked->id, 'reason' => 'retired']);
        foreach ([$visible->id, $blocked->id, null] as $id) {
            $uuid = (string) \Illuminate\Support\Str::uuid();
            QuickPayment::create(['uuid' => $uuid, 'token_hash' => hash('sha256', $uuid),
                'payer_name' => 'Persona', 'payer_email' => 'payer@example.test', 'amount_minor' => 100,
                'currency' => 'EUR', 'status' => 'paid', 'stripe_mode' => 'test', 'matched_client_id' => $id,
                'payment_details' => ['beneficiary_email' => $id === $visible->id ? 'visible@example.test' : 'blocked@example.test']]);
        }
        $token = $staff->createToken('limited-finance', ['payments:read'])->plainTextToken;
        $this->withToken($token)->getJson(route('api.quick-payments.index'))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.client_id', $visible->id)
            ->assertDontSee('blocked@example.test');
    }
    public function test_incremental_api_reports_monday_changes_after_the_payment_was_exported(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = $this->person('Administrador', 'finance@example.test');
        $client = $this->person('Cliente');
        $invoice = \App\Models\Factura::create(['id_cliente' => $client->id, 'hash_factura' => 'incremental', 'met' => 'stripe', 'idcharge' => 'pi_incremental']);
        $receipt = \App\Models\Compras::create(['id_user' => $client->id, 'hash_factura' => 'incremental', 'source' => 'quick_payment',
            'servicio_hs_id' => 'quick_payment:incremental', 'pagado' => 1, 'monto' => 599, 'paid_at' => now(),
            'metadata' => ['crm_payment_sync' => ['providers' => ['monday' => ['status' => 'pending']]]]]);
        $uuid = (string) \Illuminate\Support\Str::uuid();
        QuickPayment::create(['uuid' => $uuid, 'token_hash' => hash('sha256', $uuid), 'payer_name' => 'Persona',
            'payer_email' => 'payer@example.test', 'amount_minor' => 59900, 'currency' => 'EUR', 'stripe_mode' => 'test',
            'status' => 'paid', 'matched_client_id' => $client->id, 'factura_id' => $invoice->id]);
        $token = $admin->createToken('incremental-read', ['payments:read'])->plainTextToken;
        $this->travel(1)->minutes();
        $cutoff = now()->toIso8601String();
        $this->travel(1)->minutes();
        $receipt->forceFill(['metadata' => ['crm_payment_sync' => ['providers' => ['monday' => ['status' => 'synced', 'monday_item_id' => '123456']]]]])->save();
        $this->withToken($token)->getJson(route('api.quick-payments.index', ['updated_since' => $cutoff]))
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.monday_status', 'synced')
            ->assertJsonPath('data.0.monday_item_id', '123456')->assertJsonPath('data.0.updated_at', now()->toIso8601String());
        $this->travelBack();
    }

}
