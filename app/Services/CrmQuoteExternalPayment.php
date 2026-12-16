<?php

namespace App\Services;

use App\Models\{Compras, CrmQuote, CrmQuotePaymentOrder, Factura, User};
use App\Services\Payments\ConfirmedPaymentInvoiceService;
use App\Support\QuoteMoney;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CrmQuoteExternalPayment
{
    public const METHODS = [
        'transfer' => 'Transferencia bancaria', 'mobile' => 'Pago móvil', 'zelle' => 'Zelle',
        'paypal' => 'PayPal', 'card' => 'Tarjeta fuera de la app', 'cash' => 'Efectivo', 'other' => 'Otro medio',
    ];

    public function record(CrmQuote $quote, User $actor, array $data): CrmQuotePaymentOrder
    {
        $amount = QuoteMoney::cents($data['amount']);
        $reference = trim($data['reference']);
        $identity = hash('sha256', $data['method'].'|'.mb_strtolower(preg_replace('/\s+/u', '', $reference)));
        $paidAt = Carbon::createFromFormat('!Y-m-d', $data['paid_on'], 'America/Caracas')->setTime(12, 0)->utc();

        try {
            return DB::transaction(function () use ($quote, $actor, $data, $amount, $reference, $identity, $paidAt) {
                $quote = CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
                if ($existing = CrmQuotePaymentOrder::where('external_identity', $identity)->first()) {
                    if ((int) $existing->crm_quote_id === (int) $quote->id && QuoteMoney::cents($existing->amount) === $amount
                        && $existing->paid_at->copy()->timezone('America/Caracas')->toDateString() === $data['paid_on']) return $existing;
                    throw ValidationException::withMessages(['reference' => 'Esta referencia ya está registrada en otro abono. Revise el historial antes de continuar.']);
                }
                if (Factura::whereRaw('LOWER(TRIM(idcharge)) = ?', [mb_strtolower($reference)])->exists()) {
                    throw ValidationException::withMessages(['reference' => 'Esta referencia ya figura en otro comprobante de la app. Solicite su conciliación antes de registrarla de nuevo.']);
                }
                $paidBeforeExpiry = !$quote->valid_until || $data['paid_on'] <= $quote->valid_until->toDateString();
                if (!in_array($quote->status, ['sent', 'accepted', 'partially_paid', 'expired'], true)
                    || (!$quote->paidCents() && (!$paidBeforeExpiry || ($quote->status === 'expired' && !$quote->valid_until)))) {
                    throw ValidationException::withMessages(['payment' => 'El primer abono debe haberse recibido durante la vigencia del presupuesto. Revise los pagos posteriores con el equipo.']);
                }
                $delivery = $quote->latestSentDelivery;
                if (!$quote->profile || !$delivery || (int) $delivery->revision !== (int) $quote->profile->revision || !$quote->servicio_id) {
                    throw ValidationException::withMessages(['payment' => 'Envíe la versión vigente del presupuesto con un servicio antes de registrar el abono.']);
                }
                if ($quote->paymentOrders()->whereIn('status', ['pending', 'creating', 'uncertain', 'canceling'])->exists()) {
                    throw ValidationException::withMessages(['payment' => 'Hay un pago en curso o pendiente de comprobación. Resuélvalo antes de registrar un abono externo.']);
                }
                $total = QuoteMoney::cents($quote->total);
                $previous = $quote->paidCents();
                if ($amount <= 0 || $amount > $total - $previous) {
                    throw ValidationException::withMessages(['amount' => 'El abono debe ser mayor que cero y no puede superar el saldo pendiente.']);
                }
                $uuid = (string) Str::uuid();
                $summary = ['number' => $quote->paymentOrders()->where('status', 'paid')->count() + 1,
                    'quote_total_cents' => $total, 'paid_total_cents' => $previous + $amount, 'balance_cents' => $total - $previous - $amount];
                $invoice = app(ConfirmedPaymentInvoiceService::class)->getOrCreate($quote->client_id, 'manual', null, 'quote-'.$uuid);
                $purchase = Compras::create(['id_user' => $quote->client_id, 'servicio_id' => $quote->servicio_id,
                    'servicio_hs_id' => $quote->servicio?->id_hubspot ?: $delivery->snapshot['service_name'],
                    'source' => 'crm_quote', 'descripcion' => $delivery->snapshot['title'], 'pagado' => 1,
                    'monto' => QuoteMoney::decimal($amount), 'hash_factura' => $invoice->hash_factura, 'paid_at' => $paidAt,
                    'metadata' => ['portal_record_kind' => 'quote_payment', 'display_currency' => $quote->currency,
                        'payment_source' => 'manual', 'external_method' => $data['method'], 'external_reference' => $reference,
                        'recorded_by_user_id' => $actor->id, 'crm_quote_id' => $quote->id, 'quote_number' => $quote->quote_number,
                        'quote_revision' => $quote->profile->revision, 'quote_payment_number' => $summary['number'],
                        'quote_total' => QuoteMoney::decimal($total), 'quote_paid_total' => QuoteMoney::decimal($summary['paid_total_cents']),
                        'quote_balance' => QuoteMoney::decimal($summary['balance_cents'])]]);
                $order = $quote->paymentOrders()->create(['uuid' => $uuid, 'user_id' => $quote->client_id,
                    'sequence' => (int) $quote->paymentOrders()->max('sequence') + 1, 'revision' => $quote->profile->revision,
                    'amount' => QuoteMoney::decimal($amount), 'currency' => $quote->currency, 'stripe_mode' => 'manual',
                    'snapshot' => $delivery->snapshot, 'status' => 'paid', 'paid_at' => $paidAt, 'payment_summary' => $summary,
                    'compra_id' => $purchase->id, 'factura_id' => $invoice->id, 'receipt_status' => 'manual',
                    'external_method' => $data['method'], 'external_reference' => $reference,
                    'external_identity' => $identity, 'recorded_by_user_id' => $actor->id]);
                $quote->update(['status' => $summary['balance_cents'] === 0 ? 'paid' : 'partially_paid']);
                app(CrmQuoteDeliveryService::class)->stop($quote->profile, $summary['balance_cents'] === 0 ? 'paid' : 'partial_payment');
                app(CrmQuoteBalanceFollowups::class)->paymentRecorded($quote);
                return $order;
            });
        } catch (QueryException $exception) {
            if (CrmQuotePaymentOrder::where('external_identity', $identity)->exists()) {
                throw ValidationException::withMessages(['reference' => 'Esta referencia ya está registrada en otro abono. Revise el historial antes de continuar.']);
            }
            throw $exception;
        }
    }
}
