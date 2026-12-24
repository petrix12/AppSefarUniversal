<?php

namespace App\Services\Payments;

use App\Models\{Compras, Factura, QuickPayment, QuickPaymentAllocation, User};
use App\Services\QuickPaymentCheckout;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Reconciles the declared shares of a single confirmed Stripe charge. */
class QuickPaymentAllocationService
{
    public function reconcile(int $paymentId): bool
    {
        return DB::transaction(function () use ($paymentId): bool {
            $payment = QuickPayment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            if (! $this->isConfirmedGroup($payment)) return false;

            try {
                return DB::transaction(function () use ($payment): bool {
                    $allocations = $this->allocationsForPlan($payment, initialize: true);
                    $clients = $allocations->mapWithKeys(fn ($row) => [$row->id => $row->matched_client_id
                        ? User::whereKey($row->matched_client_id)->lockForUpdate()->first()
                        : $this->uniqueCandidate($row)]);
                    $receipts = $this->verifiedReceipts($payment, $allocations);

                    foreach ($allocations as $allocation) {
                        $client = $clients->get($allocation->id);
                        if (! $client || ! $this->eligible($client) || $this->assignedElsewhere($allocations, $allocation, $client)) {
                            $allocation->update(['reconciliation_status' => 'needs_review', 'checked_at' => now()]);
                            continue;
                        }
                        $this->fulfill($payment, $allocation, $client, $receipts->get($allocation->id));
                    }

                    return $this->updateStatus($payment, $allocations);
                });
            } catch (PaymentSyncReviewException) {
                $payment->update(['reconciliation_status' => 'needs_review', 'reconciliation_checked_at' => now()]);
                return false;
            }
        });
    }

    public function match(int $allocationId, int $clientId, int $actorId, string $note): void
    {
        // Use the immutable parent ID to acquire the same locks as automatic reconciliation.
        $paymentId = QuickPaymentAllocation::findOrFail($allocationId)->quick_payment_id;
        DB::transaction(function () use ($paymentId, $allocationId, $clientId, $actorId, $note): void {
            $payment = QuickPayment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            abort_unless($this->isConfirmedGroup($payment), 409, 'El cobro grupal no está confirmado en vivo.');
            abort_if($actorId < 1 || trim($note) === '', 422, 'Indica el motivo de la vinculación.');

            try {
                $allocations = $this->allocationsForPlan($payment);
                $allocation = $allocations->firstWhere('id', $allocationId);
                abort_unless($allocation, 409, 'La asignación no pertenece al pago.');
                $client = User::whereKey($clientId)->lockForUpdate()->firstOrFail();
                abort_unless($this->eligible($client), 422, 'El representado seleccionado no tiene acceso de cliente.');
                abort_if(($allocation->matched_client_id && (int) $allocation->matched_client_id !== $clientId)
                    || $this->assignedElsewhere($allocations, $allocation, $client), 409, 'El representado ya tiene otra vinculación.');
                $receipts = $this->verifiedReceipts($payment, $allocations);
                $this->fulfill($payment, $allocation, $client, $receipts->get($allocationId), $actorId, trim($note));
                $this->updateStatus($payment, $allocations);
            } catch (PaymentSyncReviewException $exception) {
                abort(409, $exception->getMessage());
            }
        });
    }

    /** Verify the entire charge, including sibling receipts, before exposing any share to Monday. */
    public function verifiedInvoiceAllocation(QuickPayment $payment, Factura $invoice): QuickPaymentAllocation
    {
        if (! $this->isConfirmedGroup($payment)) throw new PaymentSyncReviewException('El cobro grupal no está confirmado en vivo.');
        $allocations = $this->allocationsForPlan($payment);
        $receipts = $this->verifiedReceipts($payment, $allocations);
        $allocation = $allocations->firstWhere('factura_id', $invoice->id);
        if (! $allocation || ! $receipts->has($allocation->id)) {
            throw new PaymentSyncReviewException('El comprobante no pertenece a este reparto.');
        }
        return $allocation;
    }

    private function isConfirmedGroup(QuickPayment $payment): bool
    {
        return data_get($payment->payment_details, 'beneficiary_type') === 'group'
            && $payment->status === 'paid' && $payment->stripe_mode === 'live'
            && app(QuickPaymentCheckout::class)->mode() === 'live' && $payment->currency === 'EUR'
            && preg_match('/^pi_[A-Za-z0-9]+$/D', (string) $payment->payment_intent_id);
    }

    /** Treat the checkout declaration as immutable, even if an operator retries after a partial match. */
    private function allocationsForPlan(QuickPayment $payment, bool $initialize = false): Collection
    {
        $people = data_get($payment->payment_details, 'beneficiaries');
        if ($payment->matched_client_id !== null || $payment->factura_id !== null || ! is_array($people)
            || ! array_is_list($people) || count($people) < 2 || count($people) > 10) {
            throw new PaymentSyncReviewException('El cobro no contiene un reparto válido.');
        }

        $plan = [];
        $identities = [];
        $remaining = $payment->amount_minor;
        foreach ($people as $index => $person) {
            $details = [];
            foreach (['name', 'email', 'passport'] as $field) {
                if (! is_string($person[$field] ?? null) || trim($person[$field]) === '') {
                    throw new PaymentSyncReviewException('Faltan datos de un beneficiario.');
                }
                $details[$field] = trim($person[$field]);
            }
            $identity = [mb_strtolower($details['email']), mb_strtolower($details['passport'])];
            $amount = $person['amount_minor'] ?? null;
            if (in_array($identity, $identities, true) || ! is_int($amount) || $amount <= 0 || $amount > $remaining) {
                throw new PaymentSyncReviewException('Revise los importes y las identidades del reparto.');
            }
            $identities[] = $identity;
            $remaining -= $amount;
            $plan[$index + 1] = ['beneficiary_details' => $details, 'amount_minor' => $amount];
        }
        if ($remaining !== 0) throw new PaymentSyncReviewException('El reparto no suma el importe cobrado.');

        $allocations = QuickPaymentAllocation::where('quick_payment_id', $payment->id)->orderBy('position')->lockForUpdate()->get();
        if ($initialize && $allocations->isEmpty()) {
            foreach ($plan as $position => $share) {
                $allocations->push(QuickPaymentAllocation::create($share + ['quick_payment_id' => $payment->id, 'position' => $position]));
            }
        }

        if ($allocations->count() !== count($plan)) throw new PaymentSyncReviewException('El reparto registrado está incompleto.');
        foreach ($allocations as $allocation) {
            $share = $plan[$allocation->position] ?? null;
            if (! $share || $share['amount_minor'] !== $allocation->amount_minor || $share['beneficiary_details'] !== $allocation->beneficiary_details) {
                throw new PaymentSyncReviewException('La asignación registrada difiere del reparto original.');
            }
        }
        return $allocations;
    }

    private function uniqueCandidate(QuickPaymentAllocation $allocation): ?User
    {
        $identity = $allocation->beneficiary_details;
        $candidates = User::whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower($identity['email'])])
            ->whereRaw('LOWER(TRIM(passport)) = ?', [mb_strtolower($identity['passport'])])->lockForUpdate()->get();
        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    private function eligible(User $client): bool
    {
        $roles = $client->getRoleNames();
        return $roles->contains('Cliente') && $roles->every(fn ($role) => $role === 'Cliente')
            && ! $client->hasIndividualClientBlock();
    }

    private function assignedElsewhere(Collection $allocations, QuickPaymentAllocation $current, User $client): bool
    {
        return $allocations->contains(fn ($row) => $row->id !== $current->id && (int) $row->matched_client_id === (int) $client->id);
    }

    /** Every invoice carrying the original PI must have exactly one attributable purchase and allocation. */
    private function verifiedReceipts(QuickPayment $payment, Collection $allocations): Collection
    {
        $linked = $allocations->whereNotNull('factura_id')->keyBy('factura_id');
        $invoices = Factura::where('idcharge', $payment->payment_intent_id)->orderBy('id')->lockForUpdate()->get();
        if ($invoices->count() !== $linked->count()) throw new PaymentSyncReviewException('La referencia Stripe tiene comprobantes ajenos o faltantes.');

        $receipts = collect();
        foreach ($invoices as $invoice) {
            $allocation = $linked->get($invoice->id);
            if (! $allocation || $invoice->met !== 'stripe' || ! $allocation->matched_client_id
                || (int) $allocation->matched_client_id !== (int) $invoice->id_cliente
                || blank($invoice->hash_factura) || Factura::where('hash_factura', $invoice->hash_factura)->count() !== 1
                || QuickPayment::where('factura_id', $invoice->id)->exists()) {
                throw new PaymentSyncReviewException('El comprobante Stripe tiene otra vinculación.');
            }
            $rows = Compras::where('hash_factura', $invoice->hash_factura)->lockForUpdate()->get();
            $receipt = $rows->first();
            if ($rows->count() !== 1 || $receipt->source !== 'quick_payment' || (int) $receipt->pagado !== 1
                || (int) $receipt->id_user !== (int) $allocation->matched_client_id
                || (int) round($receipt->monto * 100) !== $allocation->amount_minor
                || data_get($receipt->metadata, 'quick_payment_id') !== (int) $payment->id
                || data_get($receipt->metadata, 'quick_payment_allocation_id') !== (int) $allocation->id
                || data_get($receipt->metadata, 'gateway_reference') !== $payment->payment_intent_id
                || data_get($receipt->metadata, 'display_currency') !== 'EUR') {
                throw new PaymentSyncReviewException('El recibo no acredita el importe o la identidad de la asignación.');
            }
            $receipts->put($allocation->id, $receipt);
        }
        return $receipts;
    }

    private function fulfill(QuickPayment $payment, QuickPaymentAllocation $allocation, User $client, ?Compras $receipt,
        ?int $actorId = null, string $note = 'Beneficiario identificado automáticamente.'): void
    {
        if (! $allocation->matched_client_id) {
            $allocation->fill(['matched_client_id' => $client->id, 'matched_by' => $actorId, 'matched_at' => now(), 'match_note' => $note]);
        }

        if (! $receipt) {
            $concept = trim($payment->receiptConcept());
            if ($concept === '') throw new PaymentSyncReviewException('Falta el concepto del comprobante.');
            $hash = 'quick-payment-'.$payment->uuid.'-'.$allocation->position;
            if (Factura::where('hash_factura', $hash)->exists() || Compras::where('hash_factura', $hash)->exists()) {
                throw new PaymentSyncReviewException('La referencia del comprobante ya está en uso.');
            }
            $invoice = app(ConfirmedPaymentInvoiceService::class)->getOrCreate($client->id, 'stripe', $payment->payment_intent_id, $hash);
            if (! $invoice->wasRecentlyCreated) throw new PaymentSyncReviewException('La asignación ya tiene otro comprobante.');
            $allocation->factura_id = $invoice->id;
            $details = $payment->payment_details;
            $receipt = Compras::create([
                'id_user' => $client->id, 'source' => 'quick_payment', 'servicio_hs_id' => $hash,
                'descripcion' => $concept, 'pagado' => 1, 'monto' => $allocation->amount_minor / 100,
                'hash_factura' => $hash, 'paid_at' => $payment->paid_at ?: now(),
                'metadata' => [
                    'portal_record_kind' => 'quick_payment', 'display_currency' => 'EUR', 'gateway_reference' => $payment->payment_intent_id,
                    'quick_payment_id' => (int) $payment->id, 'quick_payment_allocation_id' => (int) $allocation->id, 'concept' => $concept,
                    'service_label' => $details['service_label'] ?? null, 'payment_kind' => $details['payment_kind'] ?? null,
                    'quote_reference' => $details['quote_reference'] ?? null,
                ],
            ]);
        }
        $allocation->fill(['reconciliation_status' => 'completed', 'checked_at' => now()])->save();
        app(QuickPaymentInvoiceService::class)->queueMondayReceipt($receipt);
    }

    private function updateStatus(QuickPayment $payment, Collection $allocations): bool
    {
        $complete = $allocations->every(fn ($row) => $row->reconciliation_status === 'completed' && $row->factura_id);
        $payment->update(['reconciliation_status' => $complete ? 'completed' : 'needs_review', 'reconciliation_checked_at' => now()]);
        return $complete;
    }
}
