<?php

namespace Tests\Feature;

use App\Models\{Compras, Factura, QuickPayment, User};
use App\Services\Payments\QuickPaymentReconciliation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Facades\{Http, Mail, Queue};
use Tests\TestCase;

class QuickPaymentReconciliationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'services.stripe.secret' => 'sk_live_fixture',
            'app.key' => 'base64:'.base64_encode(str_repeat('q', 32))]);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $t): void {
            $t->id(); $t->string('name'); $t->string('email'); $t->string('passport')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_12_14_100000_create_quick_payments_table.php'))->up();
        (require database_path('migrations/2026_12_14_110000_add_invoice_details_to_quick_payments.php'))->up();
        Schema::table('quick_payments', function (Blueprint $t): void {
            $t->text('payment_details')->nullable(); $t->string('reconciliation_status')->nullable();
            $t->timestamp('reconciliation_checked_at')->nullable();
        });
        Schema::create('facturas', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('id_cliente'); $t->string('hash_factura');
            $t->string('met')->nullable(); $t->string('idcharge')->nullable(); $t->string('idcus')->nullable(); $t->timestamps();
        });
        Schema::create('compras', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('id_user'); $t->string('source')->nullable();
            $t->string('servicio_hs_id'); $t->text('descripcion')->nullable(); $t->integer('pagado')->default(0);
            $t->decimal('monto', 12, 2); $t->string('hash_factura')->nullable(); $t->json('metadata')->nullable();
            $t->timestamp('paid_at')->nullable(); $t->timestamps();
        });
        Schema::create('roles', function (Blueprint $t): void { $t->id(); $t->string('name'); $t->string('guard_name'); });
        Schema::create('model_has_roles', function (Blueprint $t): void {
            $t->unsignedBigInteger('role_id'); $t->string('model_type'); $t->unsignedBigInteger('model_id');
            $t->primary(['role_id', 'model_id', 'model_type']);
        });
        Schema::create('user_access_blocks', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('reason')->nullable(); $t->timestamps();
        });
        DB::table('roles')->insert([['name' => 'Cliente', 'guard_name' => 'web'], ['name' => 'Administrador', 'guard_name' => 'web']]);
    }

    public function test_third_party_payer_does_not_override_unique_beneficiary_identity_and_retry_is_idempotent(): void
    {
        $beneficiary = $this->user('Beneficiary', 'client@example.test', 'P-123', true);
        $payment = $this->payment(['payer_email' => 'payer@example.test', 'payment_details' => [
            'beneficiary_type' => 'other', 'beneficiary_name' => 'Beneficiary',
            'beneficiary_email' => ' CLIENT@example.test ', 'beneficiary_passport' => ' p-123 ',
            'service_label' => 'Fase 1: Traducción', 'payment_kind' => 'deposit',
        ]]);

        $service = app(QuickPaymentReconciliation::class);
        $this->assertTrue($service->reconcile($payment->id));
        $this->assertTrue($service->reconcile($payment->id));
        $fresh = $payment->fresh();
        $this->assertSame($beneficiary->id, (int) $fresh->matched_client_id);
        $this->assertSame('completed', $fresh->reconciliation_status);
        $this->assertSame('Beneficiario identificado automáticamente.', $fresh->match_note);
        $this->assertSame(1, Factura::count());
        $this->assertSame(1, Compras::count());
        $this->assertSame($beneficiary->id, (int) Compras::sole()->id_user);
        $this->assertSame('Fase 1: Traducción · Inicial · Servicio acordado', Compras::sole()->descripcion);
    }

    public function test_missing_legacy_only_and_ambiguous_identity_are_reviewed_without_invoice(): void
    {
        $this->user('Client', 'same@example.test', 'A-1', true);
        $this->user('Client 2', ' SAME@example.test ', 'a-1', true);
        foreach ([[], ['beneficiary_email' => 'same@example.test'], [
            'beneficiary_type' => 'other', 'beneficiary_email' => 'same@example.test', 'beneficiary_passport' => 'A-1',
        ]] as $index => $details) {
            $payment = $this->payment(['payer_email' => 'same@example.test', 'payment_details' => $details]);
            $this->assertFalse(app(QuickPaymentReconciliation::class)->reconcile($payment->id), 'case '.$index);
            $this->assertSame('needs_review', $payment->fresh()->reconciliation_status);
        }
        $this->assertSame(0, Factura::count());
        $this->assertSame(0, Compras::count());
    }

    public function test_internal_and_blocked_users_are_never_auto_matched(): void
    {
        $internal = $this->user('Internal', 'internal@example.test', 'I-1', false);
        $blocked = $this->user('Blocked', 'blocked@example.test', 'B-1', true);
        DB::table('user_access_blocks')->insert(['user_id' => $blocked->id, 'reason' => 'retired']);
        foreach ([['internal@example.test', 'I-1'], ['blocked@example.test', 'B-1']] as [$email, $passport]) {
            $payment = $this->payment(['payment_details' => [
                'beneficiary_type' => 'other', 'beneficiary_email' => $email, 'beneficiary_passport' => $passport,
            ]]);
            $this->assertFalse(app(QuickPaymentReconciliation::class)->reconcile($payment->id));
            $this->assertSame('needs_review', $payment->fresh()->reconciliation_status);
        }
        $this->assertSame(0, Factura::count());
        $this->assertSame(0, Compras::count());
    }

    public function test_test_mode_and_unpaid_payments_do_not_create_invoices(): void
    {
        foreach ([['stripe_mode' => 'test'], ['status' => 'pending']] as $override) {
            $payment = $this->payment($override + ['payment_details' => [
                'beneficiary_type' => 'other', 'beneficiary_email' => 'client@example.test', 'beneficiary_passport' => 'P-1',
            ]]);
            $this->assertFalse(app(QuickPaymentReconciliation::class)->reconcile($payment->id));
        }
        $this->assertSame(0, Factura::count());
        $this->assertSame(0, Compras::count());
    }

    public function test_explicit_match_is_preserved_and_conflicting_charge_invoice_is_not_duplicated(): void
    {
        $client = $this->user('Explicit', 'explicit@example.test', 'E-1', true);
        $other = $this->user('Other', 'other@example.test', 'O-1', true);
        Factura::create(['id_cliente' => $other->id, 'hash_factura' => 'existing', 'met' => 'stripe', 'idcharge' => 'pi_reconcile']);
        $payment = $this->payment(['payment_intent_id' => 'pi_reconcile', 'matched_client_id' => $client->id,
            'matched_by' => 42, 'payment_details' => ['beneficiary_email' => 'other@example.test', 'beneficiary_passport' => 'O-1']]);

        try {
            app(QuickPaymentReconciliation::class)->reconcile($payment->id);
            $this->fail('Expected conflicting invoice to be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame($client->id, (int) $payment->fresh()->matched_client_id);
        $this->assertSame(42, (int) $payment->fresh()->matched_by);
        $this->assertSame('failed', $payment->fresh()->reconciliation_status);
        $this->assertSame(1, Factura::count());
        $this->assertSame(0, Compras::count());
    }

    public function test_manually_existing_receipt_keeps_its_original_concept(): void
    {
        $client = $this->user('Client', 'client@example.test', 'C-1', true);
        $invoice = Factura::create(['id_cliente' => $client->id, 'hash_factura' => 'manual-hash',
            'met' => 'stripe', 'idcharge' => 'pi_manual']);
        Compras::create(['id_user' => $client->id, 'source' => 'quick_payment', 'servicio_hs_id' => 'manual',
            'descripcion' => 'Concepto manual anterior', 'pagado' => 1, 'monto' => 123.45,
            'hash_factura' => 'manual-hash', 'metadata' => ['concept' => 'Concepto manual anterior']]);
        $payment = $this->payment(['payment_intent_id' => 'pi_manual', 'matched_client_id' => $client->id,
            'factura_id' => $invoice->id, 'payment_concept' => 'Texto nuevo que no debe sustituir el anterior']);

        $this->assertTrue(app(QuickPaymentReconciliation::class)->reconcile($payment->id));
        $this->assertSame('Concepto manual anterior', Compras::sole()->descripcion);
        $this->assertSame(1, Factura::count());
        $this->assertSame(1, Compras::count());
    }

    public function test_explicit_blocked_match_and_duplicate_identity_with_blocked_candidate_need_review(): void
    {
        $blocked = $this->user('Blocked', 'blocked@example.test', 'B-9', true);
        DB::table('user_access_blocks')->insert(['user_id' => $blocked->id, 'reason' => 'retired']);
        $explicit = $this->payment(['matched_client_id' => $blocked->id]);
        $this->assertFalse(app(QuickPaymentReconciliation::class)->reconcile($explicit->id));
        $this->assertSame('needs_review', $explicit->fresh()->reconciliation_status);

        $eligible = $this->user('Eligible', 'duplicate@example.test', 'D-1', true);
        $other = $this->user('Blocked duplicate', ' DUPLICATE@example.test ', ' d-1 ', true);
        DB::table('user_access_blocks')->insert(['user_id' => $other->id, 'reason' => 'retired']);
        $duplicate = $this->payment(['payment_details' => ['beneficiary_type' => 'other',
            'beneficiary_email' => 'duplicate@example.test', 'beneficiary_passport' => 'D-1']]);
        $this->assertFalse(app(QuickPaymentReconciliation::class)->reconcile($duplicate->id));
        $this->assertSame('needs_review', $duplicate->fresh()->reconciliation_status);
        $this->assertSame(0, Factura::count());
        $this->assertSame(0, Compras::count());
    }

    public function test_user_with_client_and_internal_roles_is_not_auto_matched_or_used_as_explicit_match(): void
    {
        $mixed = $this->user('Mixed role', 'mixed@example.test', 'M-1', true);
        DB::table('model_has_roles')->insert(['role_id' => 2, 'model_type' => User::class, 'model_id' => $mixed->id]);
        foreach ([['matched_client_id' => $mixed->id], ['payment_details' => ['beneficiary_type' => 'other',
            'beneficiary_email' => 'mixed@example.test', 'beneficiary_passport' => 'M-1']]] as $override) {
            $payment = $this->payment($override);
            $this->assertFalse(app(QuickPaymentReconciliation::class)->reconcile($payment->id));
            $this->assertSame('needs_review', $payment->fresh()->reconciliation_status);
        }
        $this->assertSame(0, Factura::count());
        $this->assertSame(0, Compras::count());
    }

    private function user(string $name, string $email, string $passport, bool $client): User
    {
        $id = DB::table('users')->insertGetId(['name' => $name, 'email' => $email, 'passport' => $passport]);
        if ($client) DB::table('model_has_roles')->insert(['role_id' => 1, 'model_type' => User::class, 'model_id' => $id]);
        return User::findOrFail($id);
    }

    private function payment(array $overrides = []): QuickPayment
    {
        return QuickPayment::create($overrides + [
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token_hash' => hash('sha256', random_bytes(32)),
            'payer_name' => 'Payer', 'payer_email' => 'payer@example.test', 'amount_minor' => 12345,
            'currency' => 'EUR', 'status' => 'paid', 'stripe_mode' => 'live', 'payment_intent_id' => 'pi_'.bin2hex(random_bytes(8)),
            'paid_at' => now(), 'payment_concept' => 'Servicio acordado',
        ]);
    }
}
