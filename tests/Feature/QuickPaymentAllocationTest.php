<?php

namespace Tests\Feature;

use App\Models\{Compras, Factura, QuickPayment, QuickPaymentAllocation, User};
use App\Services\Payments\{MondayCosSaleService, PaymentSyncReviewException, QuickPaymentAllocationService, QuickPaymentReconciliation};
use Illuminate\Support\Facades\{DB, Http, Mail, Queue, Schema};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\RegistrationSchema;
use Tests\TestCase;

class QuickPaymentAllocationTest extends TestCase
{
    use RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'services.stripe.secret' => 'sk_live_fixture',
            'services.monday.cos_sales_enabled' => true, 'services.monday.token' => 'test-only',
            'app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->createRegistrationSchema();
        Schema::table('facturas', function ($table) {
            $table->string('idcharge')->nullable();
            $table->string('idcus')->nullable();
        });
        foreach (['2026_12_14_100000_create_quick_payments_table', '2026_12_14_110000_add_invoice_details_to_quick_payments',
            '2026_12_24_090000_add_beneficiary_details_to_quick_payments', '2026_12_24_140000_create_quick_payment_allocations'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        Schema::create('user_access_blocks', function ($table) { $table->id(); $table->unsignedBigInteger('user_id'); });
    }

    private function group(array $second = [], array $changes = []): QuickPayment
    {
        return QuickPayment::create($changes + [
            'uuid' => (string) Str::uuid(), 'token_hash' => hash('sha256', random_bytes(16)),
            'payer_name' => 'Pagador', 'payer_email' => 'first@example.test', 'amount_minor' => 9901,
            'currency' => 'EUR', 'status' => 'paid', 'stripe_mode' => 'live', 'payment_intent_id' => 'pi_'.bin2hex(random_bytes(5)),
            'paid_at' => now(), 'payment_concept' => 'Cotización aprobada', 'payment_details' => [
                'beneficiary_type' => 'group', 'service_label' => 'Italiana', 'payment_kind' => 'deposit', 'quote_reference' => 'COT-8',
                'beneficiaries' => [
                    ['name' => 'Uno', 'email' => ' FIRST@example.test ', 'passport' => ' p1 ', 'amount_minor' => 3001],
                    $second + ['name' => 'Dos', 'email' => 'second@example.test', 'passport' => 'P2', 'amount_minor' => 6900],
                ],
            ],
        ]);
    }

    private function client(string $email, string $passport): User
    {
        $user = User::factory()->create(['email' => $email, 'passport' => $passport]);
        return $user->assignRole('Cliente');
    }

    private function reconcile(QuickPayment $payment): bool
    {
        return app(QuickPaymentReconciliation::class)->reconcile($payment->id);
    }

    public function test_each_verified_share_has_one_receipt_and_one_stable_monday_reference(): void
    {
        $first = $this->client('first@example.test', 'P1');
        $second = $this->client('second@example.test', 'P2');
        $payment = $this->group();
        $this->assertTrue($this->reconcile($payment));
        $receipts = Compras::orderBy('id')->get();
        $dates = $receipts->map(fn ($row) => $row->paid_at->toIso8601String())->all();
        $payment->update(['payment_concept' => 'Nuevo concepto']);
        $this->assertTrue($this->reconcile($payment));
        $this->assertSame(2, Compras::count());
        $this->assertSame(2, Factura::where('idcharge', $payment->payment_intent_id)->count());
        $this->assertNull($payment->fresh()->matched_client_id);
        $this->assertNull($payment->fresh()->factura_id);
        $this->assertSame('completed', $payment->fresh()->reconciliation_status);
        $this->assertSame($payment->amount_minor, (int) round(Compras::sum('monto') * 100));
        $allocations = QuickPaymentAllocation::orderBy('position')->get();
        $this->assertEquals([$first->id, $second->id], $allocations->pluck('matched_client_id')->all());
        $references = [];
        foreach ($allocations as $index => $allocation) {
            $receipt = $receipts[$index]->refresh();
            $this->assertSame($dates[$index], $receipt->paid_at->toIso8601String());
            $this->assertStringContainsString('Cotización aprobada', $receipt->descripcion);
            $this->assertSame('pending', data_get($receipt->metadata, 'crm_payment_sync.providers.monday.status'));
            $context = app(MondayCosSaleService::class)->context($allocation->invoice);
            $this->assertSame($allocation->amount_minor, (int) round($context['amount'] * 100));
            $this->assertSame($context['amount'], $context['columns']['numeric_mkqsn730']);
            $this->assertSame($payment->payment_intent_id.' | Asignación: '.$allocation->id, $context['reference']);
            $this->assertStringContainsString($context['reference'], $context['columns']['text_mkza4s9z']);
            $this->assertStringContainsString($allocation->matchedClient->name, $context['columns']['text_mkza4s9z']);
            $references[] = $context['reference'];
        }
        $this->assertCount(2, array_unique($references));
        $this->assertStringNotContainsString('first@example.test', strtolower(DB::table('quick_payment_allocations')->value('beneficiary_details')));
        $this->assertArrayNotHasKey('beneficiary_details', $allocations[0]->toArray());
        Http::assertNothingSent();
    }

    public function test_partial_reconciliation_allows_audited_manual_match_with_immutable_identity_and_amount(): void
    {
        $first = $this->client('first@example.test', 'P1');
        $payment = $this->group();
        $this->assertFalse($this->reconcile($payment));
        $this->assertSame(1, Factura::count());
        $pending = QuickPaymentAllocation::where('position', 2)->sole();
        $this->assertSame('needs_review', $pending->reconciliation_status);
        $this->assertSame('needs_review', $payment->fresh()->reconciliation_status);
        $service = app(QuickPaymentAllocationService::class);
        try {
            $service->match($pending->id, $first->id, 44, 'Revisado');
            $this->fail('No se debe emitir dos comprobantes al mismo cliente.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $second = $this->client('different@example.test', 'P9');
        $service->match($pending->id, $second->id, 44, 'Documento verificado');
        $pending->refresh();
        $date = $pending->matched_at->toIso8601String();
        $service->match($pending->id, $second->id, 88, 'Otra nota');
        $this->assertTrue($this->reconcile($payment));
        $pending->refresh();
        $this->assertSame('completed', $payment->fresh()->reconciliation_status);
        $this->assertEquals(44, $pending->matched_by);
        $this->assertSame('Documento verificado', $pending->match_note);
        $this->assertSame($date, $pending->matched_at->toIso8601String());
        $this->assertSame(6900, $pending->amount_minor);
        $this->assertEquals($second->id, $pending->invoice->id_cliente);
        $this->assertSame(2, Factura::count());
        $this->assertSame(2, Compras::count());
    }

    public function test_blocked_and_mixed_clients_stay_in_review_and_manual_match_is_denied(): void
    {
        $blocked = $this->client('first@example.test', 'P1');
        DB::table('user_access_blocks')->insert(['user_id' => $blocked->id]);
        $mixed = $this->client('second@example.test', 'P2');
        $mixed->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Administrador'));
        $payment = $this->group();
        $this->assertFalse($this->reconcile($payment));
        foreach (QuickPaymentAllocation::orderBy('position')->get() as $index => $allocation) {
            $this->assertSame('needs_review', $allocation->reconciliation_status);
            try {
                app(QuickPaymentAllocationService::class)->match($allocation->id, [$blocked, $mixed][$index]->id, 45, 'Verificado');
                $this->fail('No se debe vincular un cliente bloqueado o mixto.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        }
        $this->assertSame(0, Compras::count());
        $this->assertSame(0, Factura::count());
    }

    public function test_invalid_declarations_and_parent_with_single_owner_require_review(): void
    {
        $this->client('first@example.test', 'P1');
        foreach ([$this->group(['amount_minor' => 0]), $this->group(['amount_minor' => 100]),
            $this->group(['email' => 'first@example.test', 'passport' => 'P1']),
            $this->group([], ['matched_client_id' => 1])] as $payment) {
            $this->assertFalse($this->reconcile($payment));
            $this->assertSame('needs_review', $payment->fresh()->reconciliation_status);
        }
        $this->assertSame(0, Factura::count());
        $this->assertSame(0, QuickPaymentAllocation::count());
    }

    public function test_alien_invoice_or_tampered_sibling_prevents_further_reconciliation_or_monday_sync(): void
    {
        $client = $this->client('first@example.test', 'P1');
        $this->client('second@example.test', 'P2');
        $payment = $this->group();
        $this->assertTrue($this->reconcile($payment));
        $originalInvoice = Factura::orderBy('id')->first();
        $alienInvoice = Factura::create(['id_cliente' => $client->id, 'met' => 'stripe',
            'hash_factura' => 'alien', 'idcharge' => $payment->payment_intent_id]);
        $this->assertFalse($this->reconcile($payment));
        $this->assertRejectedByMonday($originalInvoice);
        $this->assertRejectedByMonday($alienInvoice);
        $alienInvoice->delete();
        $sibling = Compras::orderByDesc('id')->first();
        $metadata = $sibling->metadata;
        $metadata['quick_payment_allocation_id'] = 99999;
        $sibling->update(['metadata' => $metadata]);
        $this->assertRejectedByMonday($originalInvoice);
        $this->assertFalse($this->reconcile($payment));
        $this->assertSame(2, Factura::count());
        Http::assertNothingSent();
    }

    public function test_multiple_monday_writes_use_distinct_lookup_and_idempotency_keys(): void
    {
        $this->client('first@example.test', 'P1');
        $this->client('second@example.test', 'P2');
        $payment = $this->group();
        $this->assertTrue($this->reconcile($payment));
        $lookups = $keys = $amounts = [];
        Http::fake(function ($request) use (&$lookups, &$keys, &$amounts) {
            if (str_contains($request['query'], 'FindCosSale')) {
                $lookups[] = $request['variables']['filters']['rules'][0]['compare_value'][0];
                return Http::response(['data' => ['boards' => [['items_page' => ['cursor' => null, 'items' => []]]]]]);
            }
            $keys[] = $request->header('Idempotency-Key')[0];
            $columns = json_decode($request['variables']['columns'], true);
            $amounts[] = (int) round($columns['numeric_mkqsn730'] * 100);
            $this->assertStringContainsString(end($lookups), $columns['text_mkza4s9z']);
            return Http::response(['data' => ['create_item' => ['id' => (string) (500 + count($keys))]]]);
        });
        foreach (Factura::orderBy('id')->get() as $invoice) {
            $service = app(MondayCosSaleService::class);
            $this->assertSame('synced', $service->process($invoice));
            $this->assertSame('synced', $service->process($invoice, true));
        }
        $this->assertCount(2, array_unique($keys));
        $this->assertCount(2, array_unique($lookups));
        $this->assertSame([3001, 6900], $amounts);
        Http::assertSentCount(4);
    }

    public function test_pending_assignment_is_bound_to_the_paid_live_declaration_and_original_share(): void
    {
        $this->client('first@example.test', 'P1');
        $payment = $this->group();
        $this->assertFalse($this->reconcile($payment));
        $client = $this->client('manual@example.test', 'P3');
        $allocation = QuickPaymentAllocation::where('position', 2)->sole();
        foreach ([['status' => 'pending'], ['stripe_mode' => 'test'], ['payment_intent_id' => 'invalid']] as $change) {
            $original = $payment->only(array_keys($change));
            $payment->update($change);
            try {
                app(QuickPaymentAllocationService::class)->match($allocation->id, $client->id, 42, 'Revisado');
                $this->fail('El pago debe estar confirmado antes de la conciliación manual.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $payment->update($original);
        }
        $allocation->update(['amount_minor' => 6899]);
        $this->assertFalse($this->reconcile($payment));
        $this->assertRejectedByMonday(Factura::sole());
        try {
            app(QuickPaymentAllocationService::class)->match($allocation->id, $client->id, 42, 'Revisado');
            $this->fail('La modificación del importe requiere revisión.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame(1, Compras::count());
        $this->assertNull($allocation->fresh()->matched_client_id);
        $this->assertNull($allocation->fresh()->factura_id);
    }

    public function test_malformed_parent_metadata_or_unattributed_partial_receipt_never_falls_back_to_regular_sale(): void
    {
        $this->client('first@example.test', 'P1');
        $this->assertFalse($this->reconcile($this->group()));
        $invoice = Factura::sole();
        $receipt = Compras::sole();
        $metadata = $receipt->metadata;
        $metadata['quick_payment_id'] = ['unexpected'];
        $receipt->update(['metadata' => $metadata]);
        $this->assertRejectedByMonday($invoice);
        $receipt->update(['source' => 'legacy']);
        $this->assertRejectedByMonday($invoice);
        Http::assertNothingSent();
    }

    private function assertRejectedByMonday(Factura $invoice): void
    {
        try {
            app(MondayCosSaleService::class)->process($invoice);
            $this->fail('Se esperaba revisión del comprobante.');
        } catch (PaymentSyncReviewException) {
            Http::assertNothingSent();
        }
    }
}
