<?php

namespace Tests\Feature;

use App\Models\{Compras, Factura, QuickPayment, User};
use App\Services\Payments\{MondayCosSaleService, PaymentSyncReviewException, QuickPaymentInvoiceService};
use App\Services\Payments\QuickPaymentReconciliation;
use Illuminate\Support\Facades\{Http, Mail, Schema};
use Tests\TestCase;

class QuickPaymentMondaySalesTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.secret' => 'sk_live_fixture', 'services.monday.token' => 'test-only',
            'services.monday.cos_sales_enabled' => true, 'services.monday.sales_board_id' => '18393840903',
            'services.monday.sales_group_id' => 'group_mkzadajd', 'app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        Mail::fake(); Http::preventStrayRequests(); $this->createRegistrationSchema();
        Schema::table('facturas', function ($t) { $t->string('idcharge')->nullable(); $t->string('idcus')->nullable(); });
        Schema::table('compras', fn ($t) => $t->integer('phasenum')->nullable());
        (require database_path('migrations/2026_12_14_100000_create_quick_payments_table.php'))->up();
        (require database_path('migrations/2026_12_14_110000_add_invoice_details_to_quick_payments.php'))->up();
        (require database_path('migrations/2026_12_24_090000_add_beneficiary_details_to_quick_payments.php'))->up();
        Schema::create('user_access_blocks', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('reason')->nullable(); $t->timestamps(); });
    }

    private function fixture(bool $otherPayer = false): array
    {
        $user = User::factory()->create(['name' => 'Beneficiario', 'passport' => 'BEN123']);
        $payment = QuickPayment::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'token_hash' => hash('sha256', uniqid('', true)),
            'payer_name' => 'Pagador externo', 'payer_email' => 'payer@example.test', 'amount_minor' => 12900,
            'currency' => 'EUR', 'status' => 'paid', 'stripe_mode' => 'live', 'payment_intent_id' => 'pi_quickmonday',
            'paid_at' => now(), 'matched_client_id' => $user->id, 'payment_concept' => 'Consulta',
            'payment_details' => ['beneficiary_type' => $otherPayer ? 'other' : 'self', 'service_label' => 'Española Sefardi',
                'payment_kind' => 'deposit', 'quote_reference' => 'COT-42']]);
        $invoice = app(QuickPaymentInvoiceService::class)->createForMatch($payment->id, $user->id, 'Carta · Inicial');
        return [$payment, $invoice, Compras::sole()];
    }

    private function emptyLookup(): array { return ['data' => ['boards' => [['items_page' => ['cursor' => null, 'items' => []]]]]]; }

    public function test_queued_quick_receipt_creates_one_item_on_configured_board_and_group(): void
    {
        [$payment, $invoice, $receipt] = $this->fixture(true); $sales = app(MondayCosSaleService::class);
        $sales->queue($invoice); Http::assertNothingSent();
        Http::fake(function ($request) use ($payment, $invoice) {
            if (str_contains($request['query'], 'FindCosSale')) return Http::response($this->emptyLookup());
            $values = json_decode($request['variables']['columns'], true);
            $this->assertSame('Beneficiario', $values['text_mkqswz4p']); $this->assertSame(129, $values['numeric_mkqsn730']);
            $this->assertSame('EUR', $values['text_mkzawh2z']); $this->assertSame('Stripe', $values['text_mkrd13sa']);
            $this->assertSame(['labels' => ['Carta de Naturaleza Sefardí']], $values['dropdown_mkt4dwyq']);
            $this->assertStringContainsString($payment->payment_intent_id, $values['text_mkza4s9z']);
            $this->assertStringContainsString('Pagador: Pagador externo', $values['text_mkza4s9z']);
            $this->assertStringContainsString('COT-42', $values['text_mkza4s9z']);
            $this->assertSame('group_mkzadajd', $request['variables']['group']);
            return Http::response(['data' => ['create_item' => ['id' => '456789']]]);
        });
        $this->assertSame('synced', $sales->process($invoice));
        $this->assertSame('synced', $sales->process($invoice, true));
        Http::assertSentCount(2); $this->assertSame('456789', data_get($receipt->fresh()->metadata, 'crm_payment_sync.providers.monday.monday_item_id'));
        $this->assertDatabaseCount('facturas', 1); $this->assertDatabaseCount('compras', 1); $this->assertDatabaseCount('quick_payments', 1);
    }

    public function test_rejects_tampered_or_unsafe_quick_payments_without_http(): void
    {
        [$payment, $invoice, $receipt] = $this->fixture();
        $original = $receipt->getAttributes();
        foreach ([['monto' => 128], ['id_user' => 999999], ['pagado' => 0]] as $changes) {
            $receipt->setRawAttributes($original)->fill($changes)->save();
            try { app(MondayCosSaleService::class)->process($invoice, true); $this->fail('Invalid receipt must require review'); }
            catch (PaymentSyncReviewException) { $this->assertTrue(true); }
        }
        $receipt->setRawAttributes($original)->save();
        $payment->update(['stripe_mode' => 'test']);
        try { app(MondayCosSaleService::class)->process($invoice, true); $this->fail('Test payment must require review'); }
        catch (PaymentSyncReviewException) { $this->assertTrue(true); }
        Http::assertNothingSent();
    }

    public function test_receipt_must_be_the_only_line_and_payment_must_be_linked_to_invoice(): void
    {
        [$payment, $invoice] = $this->fixture();
        Compras::create(['id_user' => $invoice->id_cliente, 'source' => 'legacy', 'monto' => 1, 'pagado' => 1, 'hash_factura' => $invoice->hash_factura]);
        try { app(MondayCosSaleService::class)->queue($invoice); $this->fail('Mixed origin receipt must require review'); }
        catch (PaymentSyncReviewException) { $this->assertTrue(true); }
        Http::assertNothingSent();
    }

    public function test_automatically_matched_live_payment_queues_and_reconciles_through_the_same_receipt(): void
    {
        $user = User::factory()->create(['name' => 'Auto Beneficiary', 'passport' => 'AUTO42']);
        $user->assignRole('Cliente');
        $payment = QuickPayment::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'token_hash' => hash('sha256', uniqid('', true)),
            'payer_name' => 'Auto Payer', 'payer_email' => 'payer@example.test', 'amount_minor' => 7000,
            'currency' => 'EUR', 'status' => 'paid', 'stripe_mode' => 'live', 'payment_intent_id' => 'pi_automonday',
            'paid_at' => now(), 'payment_concept' => 'Auto service', 'payment_details' => [
                'beneficiary_type' => 'other', 'beneficiary_email' => $user->email, 'beneficiary_passport' => ' auto42 ',
                'service_label' => 'Italiana', 'payment_kind' => 'full', 'quote_reference' => 'AUTO-COT-9']]);
        $this->assertTrue(app(QuickPaymentReconciliation::class)->reconcile($payment->id));
        $payment->refresh(); $invoice = Factura::findOrFail($payment->factura_id); $receipt = Compras::sole();
        $this->assertSame($user->id, (int) $payment->matched_client_id);
        Http::fake(fn ($request) => Http::response(str_contains($request['query'], 'mutation')
            ? ['data' => ['create_item' => ['id' => '777001']]] : $this->emptyLookup()));
        $sales = app(MondayCosSaleService::class); $sales->queue($invoice);
        $this->assertSame('synced', $sales->process($invoice)); Http::assertSentCount(2);
        $this->assertSame(1, Compras::count()); $this->assertSame('777001', data_get($receipt->fresh()->metadata, 'crm_payment_sync.providers.monday.monday_item_id'));
    }

    public function test_block_added_after_queue_prevents_any_monday_request(): void
    {
        [$payment, $invoice] = $this->fixture();
        $sales = app(MondayCosSaleService::class); $sales->queue($invoice);
        \App\Models\UserAccessBlock::create(['user_id' => $invoice->id_cliente, 'reason' => 'test']);
        $this->assertSame('review', $sales->process($invoice));
        Http::assertNothingSent();
    }
}
