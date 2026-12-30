<?php

namespace App\Services\Payments;

use App\Models\Compras;
use App\Models\Factura;
use App\Models\QuickPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Creates the COS receipt for an already confirmed quick payment. */
class QuickPaymentInvoiceService
{
    public function createForMatch(int $paymentId, int $clientId, string $concept): Factura
    {
        return DB::transaction(function () use ($paymentId, $clientId, $concept): Factura {
            $payment = QuickPayment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            abort_if($payment->isBankTransfer(), 409, 'Una declaración de transferencia no confirma un ingreso ni permite emitir un comprobante.');
            abort_if(data_get($payment->payment_details, 'beneficiary_type') === 'group', 409, 'Un pago compartido debe registrarse mediante sus asignaciones.');
            abort_unless($payment->status === 'paid' && $payment->stripe_mode === 'live'
                && $payment->currency === 'EUR' && app(\App\Services\QuickPaymentCheckout::class)->mode() === 'live'
                && preg_match('/^pi_[A-Za-z0-9]+$/D', (string) $payment->payment_intent_id),
                409, 'El pago no cumple las condiciones para crear un comprobante real.');
            abort_unless((int) $payment->matched_client_id === $clientId, 409, 'El pago no está vinculado a este representado.');

            User::whereKey($clientId)->lockForUpdate()->firstOrFail();
            $concept = trim($concept);
            abort_if($concept === '' || mb_strlen($concept) > 500, 422, 'Indica el concepto del pago.');

            $invoice = $payment->factura_id ? Factura::findOrFail($payment->factura_id) : null;
            if ($invoice) {
                abort_unless((int) $invoice->id_cliente === $clientId && $invoice->met === 'stripe'
                    && $invoice->idcharge === $payment->payment_intent_id, 409, 'El comprobante existente requiere revisión.');
            } else {
                $chargeInvoices = Factura::where('met', 'stripe')->where('idcharge', $payment->payment_intent_id)
                    ->lockForUpdate()->get();
                abort_unless($chargeInvoices->isEmpty(), 409, 'La referencia Stripe ya está asociada a otro comprobante y requiere revisión.');
                $invoice = app(ConfirmedPaymentInvoiceService::class)->getOrCreate(
                    $clientId, 'stripe', $payment->payment_intent_id, 'quick-payment-'.$payment->uuid
                );
                abort_unless((int) $invoice->id_cliente === $clientId, 409, 'El comprobante pertenece a otro representado.');
                $payment->forceFill(['factura_id' => $invoice->id])->save();
            }

            $invoicePurchases = Compras::where('hash_factura', $invoice->hash_factura)->lockForUpdate()->get();
            $receipts = $invoicePurchases->where('source', 'quick_payment')->values();
            abort_unless($invoicePurchases->count() === $receipts->count(), 409,
                'El comprobante ya contiene otra compra y requiere revisión.');
            if ($receipts->count() > 1) abort(409, 'El pago tiene varios recibos y requiere conciliación.');
            if ($receipt = $receipts->first()) {
                abort_unless((int) $receipt->id_user === $clientId && (int) $receipt->pagado === 1
                    && (int) round((float) $receipt->monto * 100) === (int) $payment->amount_minor
                    && data_get($receipt->metadata, 'concept') === $concept,
                    409, 'El recibo existente no coincide con el pago.');
                $metadata = $receipt->metadata ?? [];
                if (data_get($metadata, 'portal_record_kind') !== 'quick_payment') {
                    $metadata['portal_record_kind'] = 'quick_payment';
                    $receipt->forceFill(['metadata' => $metadata])->save();
                }
            } else {
                $receipt = Compras::create([
                    'id_user' => $clientId,
                    'source' => 'quick_payment',
                    'servicio_hs_id' => 'quick_payment:'.$payment->uuid,
                    'descripcion' => $concept,
                    'pagado' => 1,
                    'monto' => round($payment->amount_minor / 100, 2),
                    'hash_factura' => $invoice->hash_factura,
                    'paid_at' => $payment->paid_at ?: now(),
                    'metadata' => [
                        'portal_record_kind' => 'quick_payment',
                        'display_currency' => 'EUR',
                        'gateway_reference' => $payment->payment_intent_id,
                        'quick_payment_id' => $payment->id,
                        'concept' => $concept,
                        'service_label' => data_get($payment->payment_details, 'service_label'),
                        'payment_kind' => data_get($payment->payment_details, 'payment_kind'),
                        'quote_reference' => data_get($payment->payment_details, 'quote_reference'),
                    ],
                ]);
            }

            $this->queueMondayReceipt($receipt);

            return $invoice;
        });
    }

    /** Uses the same durable Monday queue consumed by cos:sync-monday-sales for /pay. */
    public function queueMondayReceipt(Compras $receipt): void
    {
        DB::transaction(function () use ($receipt): void {
            $stored = Compras::whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            if ($stored->source !== 'quick_payment' || ! $stored->pagado || ! $stored->hash_factura) return;
            $metadata = $stored->metadata ?? [];
            if (data_get($metadata, 'crm_payment_sync.providers.monday')) return;
            data_set($metadata, 'crm_payment_sync.providers.monday', [
                'status' => 'pending', 'attempts' => 0, 'queued_at' => now()->toIso8601String(),
                'invoice_id' => $stored->factura?->id,
            ]);
            $stored->forceFill(['metadata' => $metadata])->save();
        });
    }
}
