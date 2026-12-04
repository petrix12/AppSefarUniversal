<?php

namespace Tests\Feature;

use App\Models\{Compras, Factura, User};
use App\Services\Payments\{MondayCosSaleService, PaymentSyncReviewException};
use App\Services\TeamleaderPhasePaymentService;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{Http, Mail, Schema};
use Tests\TestCase;

class CosMondaySalesTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    private Factura $invoice;
    private Compras $receipt;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-04T14:00:00Z'));
        config(['services.monday.token' => 'test-only', 'services.monday.cos_sales_enabled' => true,
            'services.monday.sales_board_id' => '18393840903', 'services.monday.sales_group_id' => 'group_mkzadajd']);
        Mail::fake(); Http::preventStrayRequests();
        $this->createRegistrationSchema();
        Schema::table('facturas', function ($t) { $t->string('idcharge')->nullable(); $t->string('idcus')->nullable(); });
        Schema::table('compras', fn ($t) => $t->integer('phasenum')->nullable());
        $user = User::factory()->create(['name' => 'Representado de prueba', 'passport' => 'TEST123']);
        $this->invoice = Factura::create(['id_cliente' => $user->id, 'hash_factura' => 'confirmed-receipt', 'met' => 'stripe', 'idcharge' => 'ch_confirmed_transaction']);
        $this->receipt = Compras::create(['id_user' => $user->id, 'hash_factura' => $this->invoice->hash_factura,
            'source' => TeamleaderPhasePaymentService::INSTALLMENT_SOURCE, 'monto' => 2411, 'pagado' => 1, 'phasenum' => 98,
            'paid_at' => Carbon::parse('2026-12-03T13:59:43Z'), 'descripcion' => 'Abono · Carta de Naturaleza',
            'metadata' => ['gateway_reference' => 'ch_confirmed_transaction', 'phase' => 98,
                'crm_payment_sync' => ['providers' => ['hubspot' => ['status' => 'review'], 'teamleader' => ['status' => 'review']]]]]);
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function remoteItem(float $amount = 2411, string $reference = 'ch_confirmed_transaction'): array
    {
        return ['id' => '123456', 'column_values' => [
            ['id' => 'text_mkza4s9z', 'text' => 'ID Pago: '.$reference.' | Servicios: Carta de Naturaleza'],
            ['id' => 'numeric_mkqsn730', 'text' => (string) $amount], ['id' => 'text_mkrd13sa', 'text' => 'Stripe'],
        ]];
    }

    private function response(array $items = []): array { return ['data' => ['boards' => [['items_page' => ['cursor' => null, 'items' => $items]]]]]; }

    private function state(): array { return data_get($this->receipt->fresh()->metadata, 'crm_payment_sync.providers.monday', []); }

    public function test_queues_locally_and_sends_one_confirmed_invoice_despite_other_crms_requiring_review(): void
    {
        $sales = app(MondayCosSaleService::class); $columns = Schema::getColumnListing('users');
        $sales->queue($this->invoice); $sales->queue($this->invoice); Http::assertNothingSent();
        Http::fake(function ($request) {
            if (str_contains($request['query'], 'FindCosSale')) return Http::response($this->response());
            $values = json_decode($request['variables']['columns'], true);
            $this->assertSame(2411, $values['numeric_mkqsn730']);
            $this->assertSame('2026-12-03', $values['date']); $this->assertSame('EUR', $values['text_mkzawh2z']);
            $this->assertSame(['labels' => ['Carta De Naturaleza']], $values['dropdown_mkt4dwyq']);
            $this->assertSame('group_mkzadajd', $request['variables']['group']);
            $this->assertStringContainsString('Comprobante App: '.$this->invoice->id, $values['text_mkza4s9z']);
            $this->assertNotEmpty($request->header('Idempotency-Key'));
            return Http::response(['data' => ['create_item' => ['id' => '123456']]]);
        });
        $this->assertSame('synced', $sales->process($this->invoice));
        $this->assertSame('synced', $sales->process($this->invoice, true));
        Http::assertSentCount(2); $this->assertSame('123456', $this->state()['monday_item_id']);
        $this->assertSame('review', data_get($this->receipt->fresh()->metadata, 'crm_payment_sync.providers.hubspot.status'));
        $this->assertDatabaseCount('compras', 1); $this->assertDatabaseCount('facturas', 1);
        $this->assertSame($columns, Schema::getColumnListing('users')); $this->assertSame(2411.0, $this->receipt->fresh()->monto);
        $data = ['purchases' => [$this->receipt->fresh()], 'cosViewRoleId' => 1];
        $this->assertStringContainsString('Monday: Sincronizado', view('crud.users.partials.payment-crm-status', $data)->render());
        $data['cosViewRoleId'] = 0;
        $this->assertStringNotContainsString('Monday', view('crud.users.partials.payment-crm-status', $data)->render());
    }

    public function test_recovers_an_existing_record_in_any_group_without_creating_or_moving_it(): void
    {
        Http::fake(['api.monday.com/*' => Http::response($this->response([$this->remoteItem()]))]);
        $this->assertSame('synced', app(MondayCosSaleService::class)->process($this->invoice, true));
        Http::assertSentCount(1); Http::assertNotSent(fn ($r) => str_contains($r['query'], 'mutation'));
        $this->assertSame('123456', $this->state()['monday_item_id']);
    }

    public function test_multiple_installments_in_one_payment_create_one_row_and_balance_mirrors_are_excluded(): void
    {
        $this->receipt->replicate()->fill(['monto' => 100])->save();
        $this->receipt->replicate()->fill(['source' => TeamleaderPhasePaymentService::PURCHASE_SOURCE, 'monto' => 9000])->save();
        $this->receipt->replicate()->fill(['source' => TeamleaderPhasePaymentService::HISTORY_SOURCE, 'monto' => 1000])->save();
        Http::fake(fn ($r) => Http::response(str_contains($r['query'], 'mutation') ? ['data' => ['create_item' => ['id' => '123456']]] : $this->response()));
        $sales = app(MondayCosSaleService::class); $sales->queue($this->invoice);
        $this->assertSame(2511.0, $sales->context($this->invoice)['amount']);
        $this->assertSame('synced', $sales->process($this->invoice)); $this->assertSame('synced', $sales->process($this->invoice));
        Http::assertSentCount(2); $this->assertDatabaseCount('compras', 4);
    }

    public function test_lost_creation_response_is_recovered_by_exact_transaction_without_another_mutation(): void
    {
        $accepted = false;
        Http::fake(function ($request) use (&$accepted) {
            if (str_contains($request['query'], 'mutation')) { $accepted = true; throw new ConnectionException('Private provider details'); }
            return Http::response($this->response($accepted ? [$this->remoteItem()] : []));
        });
        $sales = app(MondayCosSaleService::class);
        $this->assertSame('retry', $sales->process($this->invoice, true));
        $this->assertSame('synced', $sales->process($this->invoice, true));
        $this->assertSame('123456', $this->state()['monday_item_id']);
        $this->assertStringNotContainsString('Private provider details', json_encode($this->receipt->fresh()->metadata));
        $this->assertTrue($accepted);
    }

    public function test_unknown_creation_is_never_repeated_when_its_result_cannot_be_recovered(): void
    {
        $mutations = 0;
        Http::fake(function ($request) use (&$mutations) {
            if (str_contains($request['query'], 'mutation')) { $mutations++; throw new ConnectionException('Response lost'); }
            return Http::response($this->response());
        });
        $sales = app(MondayCosSaleService::class);
        $this->assertSame('retry', $sales->process($this->invoice, true));
        $this->assertSame('retry', $sales->process($this->invoice, true));
        $this->assertSame(1, $mutations); $this->assertTrue($this->state()['monday_item_create_started']);
    }

    public function test_definitive_permission_denial_can_retry_with_the_same_idempotency_key(): void
    {
        $keys = [];
        Http::fake(function ($request) use (&$keys) {
            if (!str_contains($request['query'], 'mutation')) return Http::response($this->response());
            $keys[] = $request->header('Idempotency-Key');
            return count($keys) === 1 ? Http::response(['errors' => [['message' => 'Forbidden']]], 403)
                : Http::response(['data' => ['create_item' => ['id' => '123456']]]);
        });
        $sales = app(MondayCosSaleService::class);
        $this->assertSame('retry', $sales->process($this->invoice, true));
        $this->assertFalse($this->state()['monday_item_create_started']);
        $this->assertSame('synced', $sales->process($this->invoice, true));
        $this->assertCount(2, $keys); $this->assertSame($keys[0], $keys[1]);
    }

    public function test_conflicting_amount_duplicate_remote_rows_and_prefix_matches_are_not_created_over(): void
    {
        $items = [];
        Http::fake(function ($r) use (&$items) {
            return Http::response(str_contains($r['query'], 'mutation') ? ['data' => ['create_item' => ['id' => '987654']]] : $this->response($items));
        });
        foreach ([[$this->remoteItem(2000)], [$this->remoteItem(), $this->remoteItem()]] as $items) {
            $this->assertSame('review', app(MondayCosSaleService::class)->process($this->invoice, true));
            Http::assertNotSent(fn ($r) => str_contains($r['query'], 'mutation'));
        }
        $items = [$this->remoteItem(2411, 'ch_confirmed_transaction_other')];
        $this->assertSame('synced', app(MondayCosSaleService::class)->process($this->invoice, true));
        $this->assertSame('987654', $this->state()['monday_item_id']);
    }

    public function test_unpaid_cross_account_foreign_currency_and_unconfirmed_receipts_are_rejected_without_network_calls(): void
    {
        $original = $this->receipt->getAttributes();
        foreach ([['pagado' => 0], ['id_user' => 99999], ['monto' => 0], ['metadata' => ['display_currency' => 'USD']],
            ['metadata' => ['gateway_reference' => 'another-transaction']], ['source' => TeamleaderPhasePaymentService::PURCHASE_SOURCE]] as $changes) {
            $this->receipt->setRawAttributes($original)->fill($changes)->save();
            try { app(MondayCosSaleService::class)->process($this->invoice, true); $this->fail('Unsafe context must require review'); }
            catch (PaymentSyncReviewException) { $this->assertDatabaseCount('facturas', 1); }
        }
        Http::assertNothingSent();
    }

    public function test_read_only_command_preserves_the_receipt_and_pending_worker_only_processes_queued_sales(): void
    {
        $this->artisan('cos:sync-monday-sales', ['--invoice' => [$this->invoice->id]])->expectsOutputToContain('Solo lectura')->assertExitCode(0);
        $this->assertSame([], $this->state()); Http::assertNothingSent();
        Http::fake(fn ($r) => Http::response(str_contains($r['query'], 'mutation') ? ['data' => ['create_item' => ['id' => '123456']]] : $this->response()));
        $this->artisan('cos:sync-monday-sales', ['--pending' => true, '--write' => true])->assertExitCode(0); Http::assertNothingSent();
        app(MondayCosSaleService::class)->queue($this->invoice);
        $this->artisan('cos:sync-monday-sales', ['--pending' => true, '--write' => true])->expectsOutputToContain('Monday: synced')->assertExitCode(0);
        $this->artisan('cos:sync-monday-sales', ['--pending' => true, '--write' => true])->assertExitCode(0); Http::assertSentCount(2);
    }

    public function test_active_lease_and_disabled_sync_do_not_make_remote_calls(): void
    {
        $metadata = $this->receipt->metadata;
        data_set($metadata, 'crm_payment_sync.providers.monday', ['status' => 'processing', 'lease_until' => now()->addMinutes(5)->toIso8601String()]);
        $this->receipt->update(['metadata' => $metadata]);
        $this->assertSame('processing', app(MondayCosSaleService::class)->process($this->invoice, true));
        config(['services.monday.cos_sales_enabled' => false]);
        $this->assertSame('disabled', app(MondayCosSaleService::class)->process($this->invoice, true)); Http::assertNothingSent();
    }

    public function test_phase_checkout_queues_the_sale_before_a_receipt_rendering_or_mail_failure(): void
    {
        Schema::create('negocios', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->text('carta_nat_pagado')->nullable();
            $t->date('carta_nat_fechapagado')->nullable(); $t->decimal('carta_nat_montopagado', 12, 2)->nullable(); $t->timestamps();
        });
        $user = $this->invoice->user; $this->actingAs($user);
        $deal = \App\Models\Negocio::create(['user_id' => $user->id]);
        $this->receipt->update(['pagado' => 0, 'source' => 'legacy', 'deal_id' => $deal->id, 'hash_factura' => null, 'paid_at' => null, 'metadata' => []]);
        $this->mock(\App\Services\CosProcessGroupingService::class)->shouldReceive('loadForClient')->andReturn(['deals' => collect()]);
        $this->mock(\App\Services\CosPaymentReconciliationService::class)->shouldReceive('reconcile')->andReturn(['pending' => collect([$this->receipt])]);
        \PDF::shouldReceive('loadView')->once()->andThrow(new \RuntimeException('Synthetic PDF failure'));
        try {
            app(\App\Http\Controllers\ClienteController::class)->procesarpaypalfases(
                \Illuminate\Http\Request::create('/procesarpaypalfases', 'POST', ['compraid' => $this->receipt->id, 'orderID' => 'PAYPAL_CONFIRMED']));
            $this->fail('The fixture should fail only after queuing the financial record');
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'Synthetic PDF failure') throw $exception;
            $this->assertSame('Synthetic PDF failure', $exception->getMessage());
        }
        $this->assertSame('pending', $this->state()['status']);
        $this->assertSame(1, $this->receipt->fresh()->pagado);
        $this->assertSame('PAYPAL_CONFIRMED', $this->receipt->fresh()->factura->idcharge);
        Http::assertNothingSent(); Mail::assertNothingSent();
    }
}
