<?php

namespace App\Services;

use App\Models\{Compras, CrmQuote, CrmQuotePaymentOrder, Factura, QuickPayment, User};
use App\Support\QuoteMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Applies an existing, verified quick payment without creating another charge or receipt. */
class CrmQuoteQuickPayment
{
    public function apply(QuickPayment $payment, CrmQuote $quote, User $actor): CrmQuotePaymentOrder
    {
        return DB::transaction(function () use ($payment,$quote,$actor) {
            // Quote payment confirmation uses this same lock order.
            $quote=CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $payment=QuickPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status!=='paid' || $payment->stripe_mode!=='live' || app(QuickPaymentCheckout::class)->mode()!=='live'
                || $payment->currency!=='EUR' || !preg_match('/^pi_[A-Za-z0-9]+$/D',(string)$payment->payment_intent_id)
                || !$payment->paid_at || !$payment->factura_id || !$payment->matched_client_id) {
                throw ValidationException::withMessages(['quote_id'=>'Solo se aplican pagos reales confirmados y conciliados con un representado.']);
            }
            if ((int)$quote->client_id!==(int)$payment->matched_client_id) {
                throw ValidationException::withMessages(['quote_id'=>'El presupuesto debe pertenecer al representado seleccionado.']);
            }
            $client=User::find($payment->matched_client_id);
            if (!$client) throw ValidationException::withMessages(['quote_id'=>'No se encontró el representado del pago.']);
            app(ClientRestrictionService::class)->assertDeliverable($client);
            $invoice=Factura::whereKey($payment->factura_id)->lockForUpdate()->first();
            $receipts=$invoice ? Compras::where('hash_factura',$invoice->hash_factura)->lockForUpdate()->get() : collect();
            $receipt=$receipts->count()===1 ? $receipts->first() : null;
            if (!$invoice || (int)$invoice->id_cliente!==(int)$payment->matched_client_id || $invoice->met!=='stripe'
                || $invoice->idcharge!==$payment->payment_intent_id || !$receipt || $receipt->source!=='quick_payment'
                || (int)$receipt->id_user!==(int)$payment->matched_client_id || !(int)$receipt->pagado
                || (int)round((float)$receipt->monto*100)!==$payment->amount_minor
                || (int)data_get($receipt->metadata,'quick_payment_id')!==(int)$payment->id
                || strtoupper((string)data_get($receipt->metadata,'display_currency','EUR'))!=='EUR') {
                throw ValidationException::withMessages(['quote_id'=>'El comprobante no coincide con el pago y requiere revisión.']);
            }
            $existing=CrmQuotePaymentOrder::where('payment_intent_id',$payment->payment_intent_id)->lockForUpdate()->first();
            if ($existing) {
                if ((int)$existing->crm_quote_id===(int)$quote->id && (int)$existing->compra_id===(int)$receipt->id
                    && $existing->status==='paid' && QuoteMoney::cents($existing->amount)===$payment->amount_minor) return $existing;
                throw ValidationException::withMessages(['quote_id'=>'Este pago ya está aplicado a otro presupuesto o requiere revisión.']);
            }
            if (CrmQuotePaymentOrder::where('compra_id',$receipt->id)->exists()
                || CrmQuotePaymentOrder::whereIn(DB::raw('LOWER(TRIM(external_reference))'),
                    [mb_strtolower($payment->payment_intent_id),mb_strtolower($payment->uuid)])->exists()) {
                throw ValidationException::withMessages(['quote_id'=>'Este pago ya figura en otro abono. Revise sus referencias antes de continuar.']);
            }
            $paidOn=$payment->paid_at->copy()->timezone('America/Caracas')->toDateString();
            $paidBeforeExpiry=!$quote->valid_until || $paidOn<=$quote->valid_until->toDateString();
            if (!in_array($quote->status,['sent','accepted','partially_paid','expired'],true)
                || (!$quote->paidCents() && (!$paidBeforeExpiry || ($quote->status==='expired' && !$quote->valid_until)))) {
                throw ValidationException::withMessages(['quote_id'=>'El pago inicial debe haberse recibido durante la vigencia del presupuesto.']);
            }
            $delivery=$quote->latestSentDelivery;
            if (!$quote->servicio_id || !$quote->profile || !$delivery || (int)$delivery->revision!==(int)$quote->profile->revision || $quote->currency!=='EUR') {
                throw ValidationException::withMessages(['quote_id'=>'Seleccione una versión enviada y vigente del presupuesto en EUR.']);
            }
            if ($quote->paymentOrders()->whereIn('status',['pending','creating','uncertain','canceling'])->exists()) {
                throw ValidationException::withMessages(['quote_id'=>'Hay un pago en curso o pendiente de revisión en este presupuesto.']);
            }
            $total=QuoteMoney::cents($quote->total); $previous=$quote->paidCents();
            if ($payment->amount_minor<=0 || $payment->amount_minor>$total-$previous) {
                throw ValidationException::withMessages(['quote_id'=>'El pago supera el saldo disponible del presupuesto.']);
            }
            $summary=['number'=>$quote->paymentOrders()->where('status','paid')->count()+1,'quote_total_cents'=>$total,
                'paid_total_cents'=>$previous+$payment->amount_minor,'balance_cents'=>$total-$previous-$payment->amount_minor];
            $order=$quote->paymentOrders()->create(['uuid'=>(string)Str::uuid(),'user_id'=>$payment->matched_client_id,
                'sequence'=>(int)$quote->paymentOrders()->max('sequence')+1,'revision'=>$quote->profile->revision,
                'amount'=>QuoteMoney::decimal($payment->amount_minor),'currency'=>'EUR','stripe_mode'=>'live','status'=>'paid',
                'payment_intent_id'=>$payment->payment_intent_id,'snapshot'=>$delivery->snapshot,'paid_at'=>$payment->paid_at,
                'payment_summary'=>$summary,'compra_id'=>$receipt->id,'factura_id'=>$invoice->id,'receipt_status'=>'manual',
                'recorded_by_user_id'=>$actor->id]);
            $quote->update(['status'=>$summary['balance_cents']===0?'paid':'partially_paid']);
            app(CrmQuoteDeliveryService::class)->stop($quote->profile,$summary['balance_cents']===0?'paid':'partial_payment');
            app(CrmQuoteBalanceFollowups::class)->paymentRecorded($quote);
            return $order;
        });
    }
}
