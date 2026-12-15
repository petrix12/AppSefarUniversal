<?php

namespace App\Services;

use App\Models\{Compras, CrmQuote, CrmQuoteDelivery, CrmQuotePaymentOrder, User};
use App\Services\Payments\ConfirmedPaymentInvoiceService;
use App\Support\QuoteMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CrmQuoteCheckout
{
    public function __construct(private CrmQuoteStripeGateway $stripe) {}

    public function mode(): string
    {
        return preg_match('/^(?:sk|rk)_(live|test)_/',(string)config('services.stripe.secret'),$match)?$match[1]:'unknown';
    }

    public function configured(): bool
    {
        return in_array($this->mode(),['live','test'],true)
            && str_starts_with((string)config('services.stripe.key'),'pk_'.$this->mode().'_');
    }

    public function assertOwner(CrmQuote $quote, User $user): void
    {
        abort_unless($user->hasRole('Cliente'),403,'El pago debe realizarlo el representado desde su cuenta.');
        app(ClientRestrictionService::class)->assertDeliverable($user);
        if ($quote->client_id) abort_unless((int)$quote->client_id === (int)$user->id,404);
        else {
            abort_unless($user->email_verified_at && filled($quote->lead?->email)
                && hash_equals(mb_strtolower(trim($quote->lead->email)),mb_strtolower(trim($user->email))),403,
                'Accede con la cuenta verificada del correo al que enviamos este presupuesto.');
        }
    }

    public function assertDelivery(CrmQuote $quote,CrmQuoteDelivery $delivery): void
    {
        abort_unless($delivery->exists && $delivery->status==='sent' && (int)$delivery->crm_quote_id===(int)$quote->id,404);
        abort_unless($quote->profile && $delivery->revision===$quote->profile->revision,409,
            'Solicite la versión vigente del presupuesto antes de pagar.');
        if ($quote->client) app(ClientRestrictionService::class)->assertDeliverable($quote->client);
        app(ClientRestrictionService::class)->assertEmailDeliverable($delivery->recipient_email);
    }

    private function assertAccess(CrmQuote $quote,?User $user,?CrmQuoteDelivery $delivery): void
    {
        if ($delivery) $this->assertDelivery($quote,$delivery);
        else {
            abort_unless($user,401);
            $this->assertOwner($quote,$user);
        }
    }

    public function progress(CrmQuote $quote): array
    {
        $total=QuoteMoney::cents($quote->total);
        $paid=$quote->paidCents();
        $balance=max(0,$total-$paid);
        // Quote currencies are preserved as entered; no implicit FX conversion is applied.
        $installmentAllowed=$total>=200000;
        $minimum=$total<200000 ? $total : ($total<600000 ? intdiv($total+1,2) : intdiv($total+4,5));
        $offerMinimum=CrmQuoteSefardiOffer::minimumInitialPayment(
            $quote->profile?->content ?? [], QuoteMoney::cents($quote->subtotal), $paid
        );
        if ($offerMinimum !== null) $minimum=max($minimum,$offerMinimum);
        // After a prior payment, the final residual may be smaller than the required deposit.
        $minimum=min($balance,max(100,$minimum));
        return ['total_cents'=>$total,'paid_cents'=>$paid,'balance_cents'=>$balance,'minimum_cents'=>$minimum,
            'installment_allowed'=>$installmentAllowed];
    }

    public function assertPayable(CrmQuote $quote): void
    {
        $paid=$quote->paidCents();
        abort_if(in_array($quote->status,['rejected','expired'],true) || (!$paid && $quote->isExpired()),422,
            'El presupuesto no está vigente. Solicita una actualización.');
        abort_unless(($quote->servicio_id || $paid) && QuoteMoney::cents($quote->total)>0 && $quote->currency==='EUR',422,
            'La app procesa cotizaciones en EUR. Solicite una propuesta en euros antes de pagar este presupuesto.');
        abort_unless($quote->profile && $quote->deliveries()->where('status','sent')->where('revision',$quote->profile->revision)->exists(),422,
            'Esta versión todavía no ha sido enviada al representado.');
    }

    private function chosenAmount(CrmQuote $quote,array $selection): int
    {
        $p=$this->progress($quote);
        if (($selection['payment_option']??'full')==='full') return $p['balance_cents'];
        if (!$p['installment_allowed']) {
            throw ValidationException::withMessages(['payment'=>'Los presupuestos menores de 2.000 deben pagarse en un solo pago.']);
        }
        if (($selection['payment_option']??null)!=='installment' || !Str::isUuid($selection['payment_key']??'')) {
            throw ValidationException::withMessages(['payment'=>'La solicitud de abono necesita una referencia válida.']);
        }
        $amount=QuoteMoney::cents($selection['installment_amount']??'0');
        if ($amount<$p['minimum_cents'] || $amount>$p['balance_cents']) {
            throw ValidationException::withMessages(['installment_amount'=>'El abono debe estar entre '.QuoteMoney::decimal($p['minimum_cents']).' y '.QuoteMoney::decimal($p['balance_cents']).' '.$quote->currency.'.']);
        }
        $remaining=$p['balance_cents']-$amount;
        if ($remaining>0 && $remaining<100) {
            throw ValidationException::withMessages(['installment_amount'=>'Ajuste el abono para dejar al menos 1 '.$quote->currency.' pendiente, o pague el saldo completo.']);
        }
        return $amount;
    }

    public function result(CrmQuote $quote,?CrmQuotePaymentOrder $order=null): array
    {
        $p=$this->progress($quote);
        return ['paid'=>$p['balance_cents']===0,'payment_confirmed'=>$order?->status==='paid',
            'payment_reference'=>$order?->uuid,'payment_status'=>$order?->status,
            'amount'=>$order?->amount,'currency'=>$quote->currency,
            'paid_amount'=>QuoteMoney::decimal($p['paid_cents']),'balance'=>QuoteMoney::decimal($p['balance_cents']),
            'minimum_installment'=>QuoteMoney::decimal($p['minimum_cents'])];
    }

    public function begin(CrmQuote $quote,?User $user,array $selection=[],?CrmQuoteDelivery $delivery=null): array
    {
        $this->assertAccess($quote,$user,$delivery);
        if ($quote->status==='paid') return $this->result($quote);
        if (!$this->configured()) throw ValidationException::withMessages(['payment'=>'La pasarela de la app todavía no está configurada.']);
        $order=DB::transaction(function () use ($quote,$user,$selection,$delivery) {
            $quote=CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $this->assertAccess($quote,$user,$delivery);
            $key=$selection['payment_key']??null;
            $previous=$key?CrmQuotePaymentOrder::where('checkout_key',$key)->first():null;
            if ($key && !$previous) {
                $previousId=DB::table('crm_quote_payment_requests')->where('request_key',$key)->value('order_id');
                $previous=$previousId?CrmQuotePaymentOrder::find($previousId):null;
            }
            if ($previous) {
                abort_unless((int)$previous->crm_quote_id===(int)$quote->id,409);
                if (in_array($previous->status,['paid','canceled'],true)) return $previous;
            }
            $this->assertPayable($quote);
            if (!$quote->balanceCents()) return null;
            $order=$quote->activePaymentOrder()->lockForUpdate()->first();
            if (!$order) {
                $amount=$this->chosenAmount($quote,$selection);
                $order=$quote->paymentOrders()->create(['uuid'=>(string)Str::uuid(),'user_id'=>$quote->client_id ?: $user?->id,
                    'active_quote_id'=>$quote->id,'checkout_key'=>$key,'sequence'=>(int)$quote->paymentOrders()->max('sequence')+1,
                    'revision'=>$quote->profile->revision,'amount'=>QuoteMoney::decimal($amount),'currency'=>$quote->currency,
                    'stripe_mode'=>$this->mode(),'snapshot'=>$quote->latestSentDelivery->snapshot]);
            } else {
                $orderAmount=QuoteMoney::cents($order->amount);
                $progress=$this->progress($quote);
                $isPartialOrder=$orderAmount<$progress['balance_cents'];
                $belowCurrentTier=$isPartialOrder && (!$progress['installment_allowed'] || $orderAmount<$progress['minimum_cents']);
                if ($belowCurrentTier) {
                    throw ValidationException::withMessages(['payment'=>'Este intento pendiente no cumple el mínimo vigente. Use Cambiar importe para cancelarlo y preparar el abono requerido.']);
                }
                if (isset($selection['payment_option']) && $this->chosenAmount($quote,$selection)!==$orderAmount) {
                    throw ValidationException::withMessages(['payment'=>'Ya hay un pago preparado de '.$order->amount.' '.$order->currency.'. Reanúdelo o use Cambiar importe.']);
                }
            }
            abort_unless($order->stripe_mode===$this->mode(),409,'Este intento de pago requiere revisión.');
            if ($key) {
                DB::table('crm_quote_payment_requests')->insertOrIgnore(['request_key'=>$key,'order_id'=>$order->id]);
                abort_unless((int)DB::table('crm_quote_payment_requests')->where('request_key',$key)->value('order_id')===(int)$order->id,409);
            }
            if ($order->status==='canceling') throw ValidationException::withMessages(['payment'=>'Estamos comprobando el cambio de importe. Espere unos segundos.']);
            if ($order->payment_intent_id || $order->status==='paid') return $order;
            if ($order->leased_until?->isFuture()) throw ValidationException::withMessages(['payment'=>'Estamos preparando el mismo pago. Espere unos segundos.']);
            if ($order->payment_started_at?->lt(now()->subHours(23))) throw ValidationException::withMessages(['payment'=>'El intento anterior necesita revisión antes de volver a cobrar.']);
            $order->update(['status'=>'creating','lease'=>(string)Str::uuid(),'leased_until'=>now()->addMinute(),'payment_started_at'=>$order->payment_started_at ?: now()]);
            return $order;
        });
        if (!$order) return $this->result($quote->fresh());
        if (in_array($order->status,['paid','canceled'],true)) return $this->result($quote->fresh(),$order);
        try {
            if ($order->payment_intent_id) $intent=$this->stripe->retrieve($order->payment_intent_id);
            else {
                $intent=$this->stripe->create(['amount'=>QuoteMoney::cents($order->amount),'currency'=>strtolower($order->currency),
                    'automatic_payment_methods'=>['enabled'=>true],'description'=>'Presupuesto Sefar '.$quote->quote_number,
                    'metadata'=>['sefar_flow'=>'crm_quote','quote_order'=>$order->uuid,'quote_id'=>(string)$quote->id,'user_id'=>(string)$order->user_id]],
                    'sefar-quote-'.$order->stripe_mode.'-'.$order->uuid);
                if (!preg_match('/^pi_[A-Za-z0-9]+$/D',(string)($intent['id']??''))) throw new \RuntimeException();
                CrmQuotePaymentOrder::whereKey($order->id)->where('lease',$order->lease)->whereNull('paid_at')->update([
                    'payment_intent_id'=>$intent['id'],'status'=>'pending','lease'=>null,'leased_until'=>null]);
            }
            $this->confirm($order->fresh(),$intent);
            $fresh=$order->fresh();
            return $this->result($quote->fresh(),$fresh)+['client_secret'=>in_array($fresh->status,['paid','canceled'],true)?null:($intent['client_secret']??null)];
        } catch (\Throwable) {
            if ($order->fresh()->status==='paid') return $this->result($quote->fresh(),$order->fresh());
            CrmQuotePaymentOrder::whereKey($order->id)->where('lease',$order->lease)->whereNull('paid_at')
                ->update(['status'=>'uncertain','lease'=>null,'leased_until'=>null]);
            throw ValidationException::withMessages(['payment'=>'No se confirmó la pasarela. Compruebe este mismo pago antes de reintentarlo.']);
        }
    }

    public function verify(CrmQuote $quote,?string $reference=null): ?CrmQuotePaymentOrder
    {
        $order=$reference?$quote->paymentOrders()->where('uuid',$reference)->firstOrFail():$quote->activePaymentOrder;
        if ($order && $order->status!=='paid' && $order->payment_intent_id) {
            $this->confirm($order,$this->stripe->retrieve($order->payment_intent_id));
            if ($order->fresh()->status==='canceling' && $order->leased_until?->isPast()) {
                $order->update(['status'=>'pending','lease'=>null,'leased_until'=>null]);
            }
        }
        return $order?->fresh();
    }

    public function confirm(CrmQuotePaymentOrder $order,array $intent): void
    {
        $amount=QuoteMoney::cents($order->amount);
        if (!preg_match('/^pi_[A-Za-z0-9]+$/D',(string)($intent['id']??'')) || !$order->payment_started_at
            || ($order->payment_intent_id && $order->payment_intent_id!==$intent['id']) || $order->stripe_mode!==$this->mode()
            || (array_key_exists('livemode',$intent) && $intent['livemode']!==($order->stripe_mode==='live'))
            || (int)($intent['amount']??-1)!==$amount || ($intent['currency']??null)!==strtolower($order->currency)
            || data_get($intent,'metadata.sefar_flow')!=='crm_quote' || data_get($intent,'metadata.quote_order')!==$order->uuid
            || (string)data_get($intent,'metadata.quote_id')!==(string)$order->crm_quote_id
            || (string)data_get($intent,'metadata.user_id')!==(string)$order->user_id) {
            throw ValidationException::withMessages(['payment'=>'La referencia o el importe del pago no coincide con el presupuesto.']);
        }
        if (($intent['status']??null)==='canceled') {
            CrmQuotePaymentOrder::whereKey($order->id)->whereNull('paid_at')->update([
                'status'=>'canceled','active_quote_id'=>null,'lease'=>null,'leased_until'=>null]);
            return;
        }
        if (($intent['status']??null)!=='succeeded') return;
        if ((int)($intent['amount_received']??-1)!==$amount) throw ValidationException::withMessages(['payment'=>'El importe recibido requiere revisión.']);
        DB::transaction(function () use ($order,$intent,$amount) {
            $quote=CrmQuote::whereKey($order->crm_quote_id)->lockForUpdate()->firstOrFail();
            $row=CrmQuotePaymentOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($row->status==='paid') return;
            abort_if($row->status==='canceled',409,'Este intento fue cancelado y requiere revisión.');
            if ($row->payment_intent_id && $row->payment_intent_id!==$intent['id']) abort(409);
            $total=QuoteMoney::cents($quote->total);
            $previous=$quote->paidCents();
            if ($previous+$amount>$total) throw ValidationException::withMessages(['payment'=>'El pago supera el saldo del presupuesto y requiere revisión.']);
            $summary=['number'=>$quote->paymentOrders()->where('status','paid')->count()+1,
                'quote_total_cents'=>$total,'paid_total_cents'=>$previous+$amount,'balance_cents'=>$total-$previous-$amount];
            $invoice=app(ConfirmedPaymentInvoiceService::class)->getOrCreate($row->user_id,'stripe',$intent['id'],'quote-'.$row->uuid);
            $purchase=Compras::create(['id_user'=>$row->user_id,'servicio_id'=>$quote->servicio_id,
                'servicio_hs_id'=>$quote->servicio?->id_hubspot ?: $row->snapshot['service_name'],
                'source'=>'crm_quote','descripcion'=>$row->snapshot['title'],'pagado'=>1,'monto'=>$row->amount,
                'hash_factura'=>$invoice->hash_factura,'paid_at'=>now(),'metadata'=>[
                    'portal_record_kind'=>'quote_payment','display_currency'=>$row->currency,'gateway_reference'=>$intent['id'],
                    'crm_quote_id'=>$quote->id,'quote_number'=>$quote->quote_number,'quote_revision'=>$row->revision,
                    'quote_payment_number'=>$summary['number'],'quote_total'=>QuoteMoney::decimal($total),
                    'quote_paid_total'=>QuoteMoney::decimal($summary['paid_total_cents']),'quote_balance'=>QuoteMoney::decimal($summary['balance_cents'])]]);
            $row->update(['payment_intent_id'=>$intent['id'],'status'=>'paid','paid_at'=>now(),'payment_summary'=>$summary,
                'compra_id'=>$purchase->id,'factura_id'=>$invoice->id,'active_quote_id'=>null,'lease'=>null,'leased_until'=>null]);
            $quote->update(['status'=>$summary['balance_cents']===0?'paid':'partially_paid']);
            app(CrmQuoteDeliveryService::class)->stop($quote->profile,$summary['balance_cents']===0?'paid':'partial_payment');
            app(CrmQuoteBalanceFollowups::class)->paymentRecorded($quote);
            DB::afterCommit(function () use ($row): void {
                try { \App\Jobs\SendCrmQuoteReceipt::dispatch($row->id); } catch (\Throwable) {}
            });
        });
    }

    public function cancel(CrmQuote $quote,?User $user,?CrmQuoteDelivery $delivery=null): array
    {
        $this->assertAccess($quote,$user,$delivery);
        $order=DB::transaction(function () use ($quote) {
            CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $order=$quote->activePaymentOrder()->lockForUpdate()->first();
            if (!$order) return null;
            if ($order->leased_until?->isFuture() || !$order->payment_intent_id) {
                throw ValidationException::withMessages(['payment'=>'Primero compruebe el pago pendiente. Su importe todavía no puede cambiarse.']);
            }
            $order->update(['status'=>'canceling','lease'=>(string)Str::uuid(),'leased_until'=>now()->addMinute()]);
            return $order;
        });
        if (!$order) return $this->result($quote->fresh());
        try {
            $intent=$this->stripe->retrieve($order->payment_intent_id);
            $this->confirm($order,$intent);
            if (in_array($order->fresh()->status,['paid','canceled'],true)) return $this->result($quote->fresh(),$order->fresh());
            if (!in_array($intent['status']??null,['requires_payment_method','requires_confirmation','requires_action'],true)) {
                throw ValidationException::withMessages(['payment'=>'El pago está en proceso. Compruebe su resultado antes de cambiar el importe.']);
            }
            $canceled=$this->stripe->cancel($order->payment_intent_id,'sefar-quote-cancel-'.$order->stripe_mode.'-'.$order->uuid);
            $this->confirm($order->fresh(),$canceled);
            if ($order->fresh()->status!=='canceled') throw new \RuntimeException();
            return $this->result($quote->fresh(),$order->fresh());
        } catch (\Throwable) {
            if ($order->fresh()->status==='paid') return $this->result($quote->fresh(),$order->fresh());
            CrmQuotePaymentOrder::whereKey($order->id)->where('status','canceling')
                ->update(['status'=>'uncertain','lease'=>null,'leased_until'=>null]);
            throw ValidationException::withMessages(['payment'=>'Compruebe el pago pendiente antes de cambiar su importe.']);
        }
    }
}
