<?php

namespace Tests\Feature;

use App\Models\{Compras, Factura, QuickPayment, User};
use App\Services\{CosOverpaymentReport, CosPaymentReconciliationService};
use App\Services\Payments\QuickPaymentInvoiceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class QuickPaymentInvoiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'services.stripe.secret' => 'sk_live_fixture',
            'app.key' => 'base64:'.base64_encode(str_repeat('q', 32))]);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $t): void {
            $t->id(); $t->string('name'); $t->string('email'); $t->timestamps();
        });
        (require database_path('migrations/2026_12_14_100000_create_quick_payments_table.php'))->up();
        (require database_path('migrations/2026_12_14_110000_add_invoice_details_to_quick_payments.php'))->up();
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
        Schema::create('roles', function (Blueprint $t): void {
            $t->id(); $t->string('name'); $t->string('guard_name');
        });
        Schema::create('model_has_roles', function (Blueprint $t): void {
            $t->unsignedBigInteger('role_id'); $t->string('model_type'); $t->unsignedBigInteger('model_id');
            $t->primary(['role_id', 'model_id', 'model_type']);
        });
    }

    public function test_match_creates_one_paid_invoice_receipt_visible_in_cos_without_overpayment(): void
    {
        $client = $this->user('COS client', 'client@example.test');
        $payment = QuickPayment::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token_hash' => hash('sha256', 'quick-invoice'),
            'payer_name' => 'Payer', 'payer_email' => 'payer@example.test', 'amount_minor' => 12345,
            'currency' => 'EUR', 'status' => 'paid', 'stripe_mode' => 'live', 'payment_intent_id' => 'pi_quickinvoice',
            'paid_at' => now(), 'matched_client_id' => $client->id, 'payment_concept' => 'Claimed concept',
        ]);

        $service = app(QuickPaymentInvoiceService::class);
        $invoice = $service->createForMatch($payment->id, $client->id, 'Fase 1: Traducción jurada');
        $again = $service->createForMatch($payment->id, $client->id, 'Fase 1: Traducción jurada');

        $this->assertSame($invoice->id, $again->id);
        $this->assertSame(1, Factura::count());
        $this->assertSame(1, Compras::count());
        $receipt = Compras::sole();
        $this->assertSame('quick_payment', $receipt->source);
        $this->assertSame('quick_payment', data_get($receipt->metadata, 'portal_record_kind'));
        $this->assertSame('Fase 1: Traducción jurada', $receipt->descripcion);
        $this->assertSame('quick_payment:'.$payment->uuid, $receipt->servicio_hs_id);
        $this->assertSame('Claimed concept', $payment->fresh()->payment_concept);
        $this->assertSame(123.45, (float) $receipt->monto);
        $this->assertSame($invoice->hash_factura, $receipt->factura->hash_factura);

        $displayReceipt = new Compras($receipt->getAttributes());
        $displayReceipt->id = $receipt->id;
        $client->setRelation('compras', collect([$displayReceipt]));
        auth()->setUser($client);
        $summaryHtml = view('livewire.crud.partials.user-services-summary', ['user' => $client])->render();
        $this->assertStringContainsString('Fase 1: Traducción jurada', $summaryHtml);
        $this->assertStringContainsString('Pago recibido', $summaryHtml);
        $this->assertStringNotContainsString('quick_payment:', $summaryHtml);

        $phaseRow = ['source' => 'HubSpot', 'project_id' => 'deal-1', 'project_title' => 'Existing service',
            'payment_label' => 'Phase 1', 'phase' => 1, 'currency' => 'EUR', 'effective_preestab_amount' => 100,
            'effective_paid_amount' => 140, 'overpaid_amount' => 40];
        $reconciled = app(CosPaymentReconciliationService::class)->reconcile(
            collect(), collect(), collect([$receipt]), collect([$phaseRow]),
        );
        $this->assertSame([$receipt->id], $reconciled['paid']->pluck('id')->all());
        $this->assertSame(263.45, $reconciled['summary']->firstWhere('currency', 'EUR')['paid']);
        app(CosOverpaymentReport::class)->remember($client, $reconciled['rows']);
        $overpayments = app(CosOverpaymentReport::class)->get($client)['rows'];
        $this->assertCount(1, $overpayments);
        $this->assertSame('Phase 1', $overpayments[0]['payment_label']);
        $this->assertSame(40, $overpayments[0]['overpaid_amount']);
    }

    public function test_retry_cannot_attach_an_existing_invoice_to_a_different_client(): void
    {
        $client = $this->user('First', 'first@example.test');
        $other = $this->user('Second', 'second@example.test');
        $payment = QuickPayment::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token_hash' => hash('sha256', 'wrong-client'),
            'payer_name' => 'Payer', 'payer_email' => 'payer@example.test', 'amount_minor' => 10000,
            'currency' => 'EUR', 'status' => 'paid', 'stripe_mode' => 'live', 'payment_intent_id' => 'pi_wrongclient',
            'paid_at' => now(), 'matched_client_id' => $client->id,
        ]);
        app(QuickPaymentInvoiceService::class)->createForMatch($payment->id, $client->id, 'Concept');

        try {
            app(QuickPaymentInvoiceService::class)->createForMatch($payment->id, $other->id, 'Concept');
            $this->fail('Expected an existing client match to be enforced.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame(1, Factura::count());
        $this->assertSame(1, Compras::count());
    }

    public function test_existing_charge_invoice_from_another_flow_is_not_duplicated(): void
    {
        $client = $this->user('Client', 'client@example.test');
        $other = $this->user('Other', 'other@example.test');
        Factura::create(['id_cliente' => $other->id, 'hash_factura' => 'already-used',
            'met' => 'stripe', 'idcharge' => 'pi_sharedcharge']);
        $payment = QuickPayment::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token_hash' => hash('sha256', 'shared-charge'),
            'payer_name' => 'Payer', 'payer_email' => 'payer@example.test', 'amount_minor' => 10000,
            'currency' => 'EUR', 'status' => 'paid', 'stripe_mode' => 'live', 'payment_intent_id' => 'pi_sharedcharge',
            'paid_at' => now(), 'matched_client_id' => $client->id,
        ]);

        try {
            app(QuickPaymentInvoiceService::class)->createForMatch($payment->id, $client->id, 'Concept');
            $this->fail('Expected an existing Stripe invoice reference to be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame(1, Factura::count());
        $this->assertSame(0, Compras::count());
    }

    private function user(string $name, string $email): User
    {
        $id = DB::table('users')->insertGetId(['name' => $name, 'email' => $email]);
        return User::findOrFail($id);
    }
}
