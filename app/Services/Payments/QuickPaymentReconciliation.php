<?php

namespace App\Services\Payments;

use App\Models\QuickPayment;
use App\Models\Factura;
use App\Models\User;
use App\Services\QuickPaymentCheckout;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Automatically links explicitly identified beneficiaries to paid live quick payments. */
class QuickPaymentReconciliation
{
    public function reconcile(int $paymentId): bool
    {
        try {
            return DB::transaction(function () use ($paymentId): bool {
                $payment = QuickPayment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
                if ($payment->status !== 'paid' || $payment->stripe_mode !== 'live'
                    || app(QuickPaymentCheckout::class)->mode() !== 'live'
                    || ! preg_match('/^pi_[A-Za-z0-9]+$/D', (string) $payment->payment_intent_id)) {
                    return false;
                }

                if (data_get($payment->payment_details, 'beneficiary_type') === 'group') {
                    return app(QuickPaymentAllocationService::class)->reconcile($paymentId);
                }

                $clientId = $payment->matched_client_id;
                if (! $clientId) {
                    $details = is_array($payment->payment_details) ? $payment->payment_details : [];
                    $email = $this->normalize($details['beneficiary_email'] ?? null);
                    $passport = $this->normalize($details['beneficiary_passport'] ?? null);
                    if (($details['beneficiary_type'] ?? null) !== 'other' && ($details['beneficiary_type'] ?? null) !== 'self') {
                        return $this->needsReview($payment);
                    }
                    if ($email === '' || $passport === '') return $this->needsReview($payment);

                    $matches = User::whereRaw('LOWER(TRIM(email)) = ?', [$email])
                        ->whereRaw('LOWER(TRIM(passport)) = ?', [$passport])->get();
                    if ($matches->count() !== 1) return $this->needsReview($payment);
                    $candidate = $matches->first();
                    if (! $this->isEligibleClient($candidate)) return $this->needsReview($payment);
                    $clientId = $candidate->id;
                    $payment->forceFill([
                        'matched_client_id' => $clientId,
                        'matched_at' => $payment->matched_at ?: now(),
                        'match_note' => 'Beneficiario identificado automáticamente.',
                    ])->save();
                }

                $client = User::whereKey($clientId)->lockForUpdate()->first();
                if (! $client || ! $this->isEligibleClient($client)) return $this->needsReview($payment);

                // Existing invoices keep their original receipt text. Verify the
                // whole association instead of reconstructing a potentially new concept.
                if ($payment->factura_id) {
                    $invoice = Factura::find($payment->factura_id);
                    if (! $invoice || (int) $invoice->id_cliente !== (int) $clientId
                        || $invoice->met !== 'stripe' || $invoice->idcharge !== $payment->payment_intent_id) {
                        abort(409, 'El comprobante existente requiere revisión.');
                    }
                    $rows = \App\Models\Compras::where('hash_factura', $invoice->hash_factura)->lockForUpdate()->get();
                    $receipts = $rows->where('source', 'quick_payment')->values();
                    if ($rows->count() !== 1 || $receipts->count() !== 1) return $this->needsReview($payment);
                    $receipt = $receipts->first();
                    if ((int) $receipt->id_user !== (int) $clientId || (int) $receipt->pagado !== 1
                        || (int) round((float) $receipt->monto * 100) !== (int) $payment->amount_minor) {
                        abort(409, 'El recibo existente requiere revisión.');
                    }
                    app(QuickPaymentInvoiceService::class)->queueMondayReceipt($receipt);
                    $payment->forceFill(['reconciliation_status' => 'completed', 'reconciliation_checked_at' => now()])->save();
                    return true;
                }

                $concept = trim($payment->receiptConcept());
                if ($concept === '') return $this->needsReview($payment);
                app(QuickPaymentInvoiceService::class)->createForMatch((int) $payment->id, (int) $clientId, $concept);
                $payment->forceFill(['reconciliation_status' => 'completed', 'reconciliation_checked_at' => now()])->save();
                return true;
            });
        } catch (Throwable $exception) {
            QuickPayment::whereKey($paymentId)->update([
                'reconciliation_status' => 'failed', 'reconciliation_checked_at' => now(),
            ]);
            throw $exception;
        }
    }

    private function needsReview(QuickPayment $payment): bool
    {
        $payment->forceFill(['reconciliation_status' => 'needs_review', 'reconciliation_checked_at' => now()])->save();
        return false;
    }

    private function normalize(mixed $value): string
    {
        return mb_strtolower(trim((string) $value));
    }

    private function isEligibleClient(User $user): bool
    {
        $roles = $user->getRoleNames();
        return $roles->contains('Cliente')
            && $roles->every(fn (string $role): bool => $role === 'Cliente')
            && ! $user->hasIndividualClientBlock();
    }
}
