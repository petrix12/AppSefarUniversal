<?php

namespace Tests\Feature;

use App\Jobs\SendBankTransferNotification;
use App\Mail\BankTransferDeclared;
use App\Models\QuickPayment;
use App\Models\User;
use App\Services\QuickPaymentBankTransfer;
use App\Services\QuickPaymentReport;
use App\Services\BankTransferReceiptStorage;
use App\Services\QuickPaymentCheckout;
use App\Services\Payments\QuickPaymentInvoiceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

require_once __DIR__.'/QuickPaymentsTest.php';

class QuickPaymentBankTransferTest extends QuickPaymentsTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2026_12_24_130000_add_checkout_ui_to_quick_payments.php',
            'database/migrations/2026_12_24_140000_create_quick_payment_allocations.php',
            'database/migrations/2026_12_29_120000_add_payment_method_to_quick_payments.php',
        ]])->assertSuccessful();
        Storage::fake('local');
    }

    private function submission(array $overrides = []): array
    {
        return array_replace([
            'request_key' => str_repeat('b', 64), 'form_version' => 2, 'payment_method' => 'bank_transfer',
            'payer_name' => 'Persona pagadora', 'payer_email' => 'payer@example.test', 'payer_document' => 'DOC-PAYER-1',
            'beneficiary_type' => 'self', 'beneficiary_passport' => 'DOC-PAYER-1',
            'service_label' => 'Auditoría de expediente', 'payment_kind' => 'installment',
            'quote_reference' => 'COT-2026-12', 'amount' => '599.00', 'currency' => 'EUR',
            'transfer_paid_on' => now()->toDateString(), 'transfer_bank' => 'Banco de prueba',
            'transfer_reference' => 'TRF-2026-001', 'transfer_notes' => 'Pago realizado desde la cuenta personal.',
        ], $overrides);
    }

    private function receipt(string $content = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% fixture\n%%EOF\n", string $name = 'recibo.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function declare(array $overrides = [], ?UploadedFile $receipt = null)
    {
        return $this->postJson(route('quick-payments.store'), array_merge($this->submission($overrides), [
            'transfer_receipt' => $receipt ?? $this->receipt(),
        ]));
    }

    private function actor(string $role, string $email): User
    {
        Role::findOrCreate($role);
        $id = DB::table('users')->insertGetId(['name' => $role, 'email' => $email]);
        $actor = User::findOrFail($id);
        $actor->assignRole($role);

        return $actor;
    }

    public function test_guest_can_declare_a_transfer_without_stripe_or_cos_and_reuse_the_existing_payment_fields(): void
    {
        config(['services.stripe.secret' => null, 'services.stripe.quick_payment_webhook_secret' => null]);
        Bus::fake();

        $response = $this->declare(['status' => 'paid', 'payment_intent_id' => 'pi_forged', 'factura_id' => 999]);
        $response->assertOk()->assertJsonPath('status', 'declared')->assertJsonPath('amount_minor', 59900)
            ->assertJsonPath('currency', 'EUR')->assertJsonPath('reference', QuickPayment::sole()->uuid);
        $this->assertSame(route('quick-payments.status', str_repeat('b', 64)), $response->json('status_url'));
        $payment = QuickPayment::sole();
        $details = $payment->payment_details;
        $this->assertSame('bank_transfer', $payment->payment_method);
        $this->assertSame('declared', $payment->status);
        $this->assertSame('none', $payment->stripe_mode);
        $this->assertNull($payment->paid_at);
        $this->assertNull($payment->payment_intent_id);
        $this->assertNull($payment->checkout_session_id);
        $this->assertNull($payment->factura_id);
        $this->assertSame('self', $details['beneficiary_type']);
        $this->assertSame($payment->payer_name, $details['beneficiary_name']);
        $this->assertSame($payment->payer_email, $details['beneficiary_email']);
        $this->assertSame('DOC-PAYER-1', $details['payer_document']);
        $this->assertSame('Auditoría de expediente', $details['service_label']);
        $this->assertSame('installment', $details['payment_kind']);
        $this->assertSame('COT-2026-12', $details['quote_reference']);
        $this->assertSame('TRF-2026-001', data_get($details, 'bank_transfer.reference'));
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('facturas', 0);
        $this->assertDatabaseCount('compras', 0);
        $this->assertStringNotContainsString('DOC-PAYER-1', $payment->getRawOriginal('payment_details'));
        $this->assertStringNotContainsString('Banco de prueba', $payment->getRawOriginal('payment_details'));
        $this->assertStringNotContainsString('private/bank-transfer-receipts', $response->getContent());
        $this->assertStringNotContainsString('%%EOF', $response->getContent());
        $this->assertSame(1, count(Storage::disk('local')->allFiles('private/bank-transfer-receipts')));
        Bus::assertDispatchedAfterResponse(SendBankTransferNotification::class);

        $this->get(route('quick-payments.status', str_repeat('b', 64)))->assertOk()
            ->assertSee('Transferencia declarada')->assertSee('pendiente de verificación')
            ->assertDontSee('Pago confirmado')->assertDontSee('private/bank-transfer-receipts');
    }

    public function test_other_and_group_beneficiaries_are_saved_with_exact_group_allocation_sum(): void
    {
        Bus::fake();
        $this->declare([
            'request_key' => str_repeat('c', 64), 'beneficiary_type' => 'other',
            'beneficiary_name' => 'Representada', 'beneficiary_email' => 'client@example.test',
            'beneficiary_passport' => 'DOC-CLIENT-9',
        ])->assertOk();
        $other = QuickPayment::where('token_hash', hash('sha256', str_repeat('c', 64)))->firstOrFail();
        $this->assertSame('Representada', data_get($other->payment_details, 'beneficiary_name'));
        $this->assertSame('client@example.test', data_get($other->payment_details, 'beneficiary_email'));
        $this->assertSame('DOC-CLIENT-9', data_get($other->payment_details, 'beneficiary_passport'));

        $group = [
            'beneficiary_type' => 'group', 'beneficiaries' => [
                ['name' => 'Persona uno', 'email' => 'one@example.test', 'passport' => 'DOC-1', 'amount' => '300.00', 'process_phase' => 'Fase 1'],
                ['name' => 'Persona dos', 'email' => 'two@example.test', 'passport' => 'DOC-2', 'amount' => '299.00'],
            ],
        ];
        $this->declare(array_merge($group, ['request_key' => str_repeat('d', 64)]))->assertOk();
        $payment = QuickPayment::where('token_hash', hash('sha256', str_repeat('d', 64)))->firstOrFail();
        $this->assertSame('group', data_get($payment->payment_details, 'beneficiary_type'));
        $this->assertSame(59900, collect(data_get($payment->payment_details, 'beneficiaries'))->sum('amount_minor'));
        $this->declare(array_merge($group, ['request_key' => str_repeat('e', 64), 'amount' => '600.00']))
            ->assertUnprocessable()->assertJsonValidationErrors('beneficiaries');
    }

    public function test_idempotent_retry_requires_the_same_receipt_and_does_not_store_another_copy(): void
    {
        Bus::fake();
        $first = $this->receipt("%PDF-1.4\nfixture one\n%%EOF\n");
        $this->declare([], $first)->assertOk();
        $this->assertCount(1, Storage::disk('local')->allFiles('private/bank-transfer-receipts'));

        $sameBytes = $this->receipt("%PDF-1.4\nfixture one\n%%EOF\n", 'reintento.pdf');
        $this->declare([], $sameBytes)->assertOk();
        $this->assertCount(1, Storage::disk('local')->allFiles('private/bank-transfer-receipts'));

        $this->declare(['transfer_reference' => 'TRF-DIFFERENT'], $this->receipt("%PDF-1.4\nfixture one\n%%EOF\n"))->assertConflict();
        $this->declare([], $this->receipt("%PDF-1.4\nfixture two\n%%EOF\n"))->assertConflict();
        $this->assertDatabaseCount('quick_payments', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles('private/bank-transfer-receipts'));
    }

    public function test_transfer_validation_rejects_unsupported_currency_future_dates_missing_fields_and_bad_receipts(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Bus::fake();
        Cache::flush();
        $this->declare(['currency' => 'USD'])->assertUnprocessable()->assertJsonValidationErrors('currency');
        Cache::flush();
        $this->declare(['transfer_paid_on' => now()->addDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('transfer_paid_on');
        Cache::flush();
        $this->declare(['transfer_bank' => str_repeat('B', 151)])->assertUnprocessable()->assertJsonValidationErrors('transfer_bank');
        Cache::flush();
        $this->declare(['transfer_reference' => str_repeat('R', 151)])->assertUnprocessable()->assertJsonValidationErrors('transfer_reference');
        Cache::flush();
        $this->declare(['transfer_notes' => str_repeat('N', 3001)])->assertUnprocessable()->assertJsonValidationErrors('transfer_notes');
        foreach (['transfer_paid_on', 'transfer_bank', 'transfer_reference', 'currency'] as $requiredField) {
            $missing = $this->submission();
            unset($missing[$requiredField]);
            Cache::flush();
            $this->postJson(route('quick-payments.store'), array_merge($missing, ['transfer_receipt' => $this->receipt()]))
                ->assertUnprocessable()->assertJsonValidationErrors($requiredField);
        }

        $withoutReceipt = $this->submission();
        Cache::flush();
        $this->postJson(route('quick-payments.store'), $withoutReceipt)->assertUnprocessable()->assertJsonValidationErrors('transfer_receipt');
        $oversize = UploadedFile::fake()->create('oversize.pdf', 5121, 'application/pdf');
        Cache::flush();
        $this->declare(['request_key' => str_repeat('c', 64)], $oversize)->assertUnprocessable()->assertJsonValidationErrors('transfer_receipt');
        $wrongExtension = $this->receipt("%PDF-1.4\nfixture\n%%EOF\n", 'receipt.txt');
        Cache::flush();
        $this->declare(['request_key' => str_repeat('d', 64)], $wrongExtension)->assertUnprocessable()->assertJsonValidationErrors('transfer_receipt');
        $spoofedMime = UploadedFile::fake()->create('spoof.pdf', 1, 'text/plain');
        Cache::flush();
        $this->declare(['request_key' => str_repeat('e', 64)], $spoofedMime)->assertUnprocessable()->assertJsonValidationErrors('transfer_receipt');
        $this->assertDatabaseCount('quick_payments', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles('private/bank-transfer-receipts'));
    }

    public function test_group_allocation_rejects_zero_value_share_even_when_the_sum_matches(): void
    {
        Bus::fake();
        $input = $this->submission([
            'request_key' => str_repeat('f', 64), 'beneficiary_type' => 'group', 'amount' => '1.00',
            'beneficiaries' => [
                ['name' => 'Persona uno', 'email' => 'one@example.test', 'passport' => 'DOC-1', 'amount' => '1.00'],
                ['name' => 'Persona dos', 'email' => 'two@example.test', 'passport' => 'DOC-2', 'amount' => '0.00'],
            ],
        ]);

        $this->postJson(route('quick-payments.store'), array_merge($input, ['transfer_receipt' => $this->receipt()]))
            ->assertUnprocessable();
        $this->assertDatabaseCount('quick_payments', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles('private/bank-transfer-receipts'));
    }

    public function test_receipt_download_is_encrypted_private_and_restricted_to_payment_reviewers(): void
    {
        Bus::fake();
        $bytes = "%PDF-1.4\nexact receipt bytes\n%%EOF\n";
        $this->declare([], $this->receipt($bytes, 'comprobante.pdf'))->assertOk();
        $payment = QuickPayment::sole();
        $path = data_get($payment->payment_details, 'bank_transfer.receipt.path');
        $this->assertStringStartsWith('private/bank-transfer-receipts/'.$payment->uuid.'/', $path);
        $this->assertStringEndsWith('.enc', $path);
        $encrypted = Storage::disk('local')->get($path);
        $this->assertNotSame($bytes, $encrypted);
        $this->assertStringNotContainsString('exact receipt bytes', $encrypted);

        $this->get(route('quick-payments.admin.transfer-receipt', $payment))->assertRedirect();
        $staff = $this->actor('Empleado', 'staff@example.test')->givePermissionTo('admin.payments');
        $this->actingAs($staff)->get(route('quick-payments.admin.transfer-receipt', $payment))->assertForbidden();
        Permission::findOrCreate('clients.blocks.review');
        $staff->givePermissionTo('clients.blocks.review');
        $download = $this->actingAs($staff)->get(route('quick-payments.admin.transfer-receipt', $payment))->assertOk();
        $this->assertSame($bytes, $download->streamedContent());
        $this->assertSame('application/pdf', $download->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));

        $client = $this->actor('Cliente', 'client@example.test')->givePermissionTo('admin.payments', 'clients.blocks.review');
        $this->actingAs($client)->get(route('quick-payments.admin.transfer-receipt', $payment))->assertForbidden();
        $admin = $this->actor('Administrador', 'admin@example.test');
        $this->actingAs($admin)->get(route('quick-payments.admin.transfer-receipt', $payment))->assertOk();
    }

    public function test_declared_transfers_are_reviewable_but_do_not_enter_income_reports_or_match_into_cos(): void
    {
        Bus::fake();
        $this->declare()->assertOk();
        $payment = QuickPayment::sole();
        $admin = $this->actor('Administrador', 'admin@example.test');
        $this->actingAs($admin)->get(route('quick-payments.admin.index', ['payment_method' => 'bank_transfer']))
            ->assertOk()->assertSee('Transferencia bancaria')->assertSee('TRF-2026-001')
            ->assertSee(route('quick-payments.admin.transfer-receipt', $payment))
            ->assertDontSee(route('quick-payments.admin.match', $payment));
        $this->assertSame(0, app(QuickPaymentReport::class)->query($admin)->count());
        $csv = $this->get(route('quick-payments.admin.export'))->assertOk()->streamedContent();
        $this->assertStringNotContainsString($payment->uuid, $csv);
        $client = $this->actor('Cliente', 'representada@example.test');
        $this->actingAs($admin)->post(route('quick-payments.admin.match', $payment), [
            'client_id' => $client->id, 'note' => 'Recepción comprobada', 'payment_concept' => 'Auditoría',
        ])->assertConflict();
        $this->assertNull($payment->fresh()->factura_id);
        $this->assertDatabaseCount('facturas', 0);
        $this->assertDatabaseCount('compras', 0);
    }

    public function test_notification_is_sent_once_to_accounting_and_scheduler_retries_without_stripe_credentials(): void
    {
        Bus::fake();
        $this->declare()->assertOk();
        $payment = QuickPayment::sole();
        config(['services.stripe.secret' => null, 'services.stripe.quick_payment_webhook_secret' => null]);
        $payment->update(['notification_failed' => true]);
        Mail::fake();
        $this->artisan('payments:reconcile-quick')->assertSuccessful();
        Mail::assertSent(BankTransferDeclared::class, 1);
        Mail::assertSent(BankTransferDeclared::class, function (BankTransferDeclared $mail): bool {
            $this->assertTrue($mail->hasTo('contabilidad@sefarvzla.com'));
            $body = $mail->render();
            $this->assertStringContainsString('Pendiente de verificación por Contabilidad', $body);
            $this->assertStringContainsString('<img', $body);
            $this->assertStringNotContainsString('%%EOF', $body);
            return true;
        });
        $this->assertNotNull($payment->fresh()->notification_sent_at);
        $this->assertFalse($payment->fresh()->notification_failed);
        $this->artisan('payments:reconcile-quick')->assertSuccessful();
        Mail::assertSent(BankTransferDeclared::class, 1);
    }

    public function test_storage_failure_rolls_back_the_declaration_and_a_retry_can_succeed(): void
    {
        Bus::fake();
        $this->mock(BankTransferReceiptStorage::class)->shouldReceive('store')->once()
            ->andThrow(\League\Flysystem\UnableToWriteFile::atLocation('fixture'));
        $this->declare()->assertStatus(503);
        $this->assertDatabaseCount('quick_payments', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles('private/bank-transfer-receipts'));

        $this->app->forgetInstance(BankTransferReceiptStorage::class);
        $this->declare()->assertOk();
        $this->assertDatabaseCount('quick_payments', 1);
    }

    public function test_database_failure_after_upload_removes_the_encrypted_receipt(): void
    {
        Bus::fake();
        QuickPayment::updating(function (QuickPayment $payment): void {
            if ($payment->isBankTransfer() && data_get($payment->payment_details, 'bank_transfer.receipt.path')) {
                throw new \RuntimeException('Fixture update failure');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->declare();
            $this->fail('The fixture must interrupt the final update.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Fixture update failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('quick_payments', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles('private/bank-transfer-receipts'));
    }

    public function test_declared_transfer_cannot_be_reused_as_stripe_or_turned_into_a_receipt(): void
    {
        Bus::fake();
        $this->declare()->assertOk();
        $payment = QuickPayment::sole();
        $card = ['request_key' => str_repeat('b', 64), 'payer_name' => $payment->payer_name,
            'payer_email' => $payment->payer_email, 'payment_concept' => $payment->payment_concept, 'amount' => '599.00'];
        $this->postJson(route('quick-payments.store'), $card)->assertConflict();
        $this->assertNull($payment->fresh()->checkout_session_id);

        $client = $this->actor('Cliente', 'client@example.test');
        $payment->update(['status' => 'paid', 'stripe_mode' => 'live', 'payment_intent_id' => 'pi_corrupt', 'matched_client_id' => $client->id]);
        config(['services.stripe.secret' => 'sk_live_fixture']);
        try {
            app(QuickPaymentInvoiceService::class)->createForMatch($payment->id, $client->id, 'Concepto');
            $this->fail('A declaration must never issue a payment receipt.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        app(QuickPaymentCheckout::class)->notify($payment->id);
        Mail::assertNotSent(\App\Mail\QuickPaymentReceived::class);
        $this->assertDatabaseCount('facturas', 0);
        $this->assertDatabaseCount('compras', 0);
    }

    public function test_migration_keeps_legacy_card_payments_and_can_be_reapplied(): void
    {
        $payment = QuickPayment::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token_hash' => hash('sha256', 'legacy-card'), 'payer_name' => 'Pagador anterior',
            'payer_email' => 'old@example.test', 'payment_concept' => 'Concepto anterior',
            'amount_minor' => 59900, 'currency' => 'EUR', 'stripe_mode' => 'live',
            'status' => 'paid', 'payment_intent_id' => 'pi_legacy']);
        $migration = require database_path('migrations/2026_12_29_120000_add_payment_method_to_quick_payments.php');
        $migration->up();
        $migration->down();
        $migration->up();
        $migration->up();
        $this->assertSame('stripe', $payment->fresh()->payment_method);
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('pi_legacy', $payment->fresh()->payment_intent_id);
        $this->assertSame('Concepto anterior', $payment->fresh()->payment_concept);
        $this->assertFalse($payment->fresh()->isBankTransfer());
    }
}
