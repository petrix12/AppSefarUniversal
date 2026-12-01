<?php
namespace App\Services;

use App\Models\{Compras, CrmQuote, CrmQuotePaymentOrder, User};
use App\Services\Payments\ConfirmedPaymentInvoiceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CrmQuoteCheckout
{
    public function __construct(private CrmQuoteStripeGateway $stripe) {}
    public function mode(): string
    {
        return preg_match('/^(?:sk|rk)_(live|test)_/',(string)config('services.stripe.secret'),$m)?$m[1]:'unknown';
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
    public function assertPayable(CrmQuote $quote): void
    {
        abort_if(in_array($quote->status,['rejected','expired'],true) || $quote->isExpired(),422,'El presupuesto no está vigente. Solicita una actualización.');
        abort_unless($quote->servicio_id && (float)$quote->total > 0 && in_array($quote->currency,['EUR','USD','GBP'],true),422,'Este presupuesto necesita revisar su servicio, importe o moneda antes del pago.');
        abort_unless($quote->profile && $quote->deliveries()->where('status','sent')->where('revision',$quote->profile->revision)->exists(),422,'Esta versión todavía no ha sido enviada al representado.');
    }
    public function begin(CrmQuote $quote, User $user): array
    {
        $this->assertOwner($quote,$user);
        if ($quote->status === 'paid') return ['paid'=>true];
        $this->assertPayable($quote);
        if (!$this->configured()) throw ValidationException::withMessages(['payment'=>'La pasarela de la app todavía no está configurada.']);
        $order=DB::transaction(function () use ($quote,$user) {
            $quote=CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $this->assertOwner($quote,$user); $this->assertPayable($quote);
            $order=$quote->paymentOrder()->lockForUpdate()->first();
            if (!$order) $order=$quote->paymentOrder()->create(['uuid'=>(string)Str::uuid(),'user_id'=>$user->id,
                'revision'=>$quote->profile->revision,'amount'=>$quote->total,'currency'=>$quote->currency,'stripe_mode'=>$this->mode(),
                'snapshot'=>$quote->deliveries()->where('status','sent')->where('revision',$quote->profile->revision)->firstOrFail()->snapshot]);
            abort_unless((int)$order->user_id===(int)$user->id && $order->stripe_mode===$this->mode(),409,'Este intento de pago requiere revisión.');
            if ($order->payment_intent_id || $order->status==='paid') return $order;
            if ($order->leased_until?->isFuture()) throw ValidationException::withMessages(['payment'=>'Estamos preparando el mismo pago. Espera unos segundos.']);
            if ($order->payment_started_at?->lt(now()->subHours(23))) throw ValidationException::withMessages(['payment'=>'El intento anterior necesita revisión antes de volver a cobrar.']);
            $order->update(['status'=>'creating','lease'=>(string)Str::uuid(),'leased_until'=>now()->addMinute(),'payment_started_at'=>$order->payment_started_at ?: now()]);
            return $order;
        });
        if ($order->status==='paid') return ['paid'=>true];
        try {
            if ($order->payment_intent_id) $intent=$this->stripe->retrieve($order->payment_intent_id);
            else {
                $intent=$this->stripe->create(['amount'=>(int)round((float)$order->amount*100),'currency'=>strtolower($order->currency),
                    'automatic_payment_methods'=>['enabled'=>true], 'description'=>'Presupuesto Sefar '.$quote->quote_number,
                    'metadata'=>['sefar_flow'=>'crm_quote','quote_order'=>$order->uuid,'quote_id'=>(string)$quote->id,'user_id'=>(string)$user->id]],
                    'sefar-quote-'.$order->stripe_mode.'-'.$order->uuid);
                if (!preg_match('/^pi_[A-Za-z0-9]+$/D',(string)($intent['id']??''))) throw new \RuntimeException();
                CrmQuotePaymentOrder::whereKey($order->id)->where('lease',$order->lease)->whereNull('paid_at')->update([
                    'payment_intent_id'=>$intent['id'],'status'=>'pending','lease'=>null,'leased_until'=>null]);
            }
            $this->confirm($order->fresh(),$intent);
            return ['paid'=>$order->fresh()->status==='paid','client_secret'=>$intent['client_secret']??null];
        } catch (\Throwable) {
            if ($order->fresh()->status==='paid') return ['paid'=>true];
            CrmQuotePaymentOrder::whereKey($order->id)->where('lease',$order->lease)->update(['status'=>'uncertain','lease'=>null,'leased_until'=>null]);
            throw ValidationException::withMessages(['payment'=>'No se confirmó la pasarela. Comprueba este mismo pago antes de reintentarlo.']);
        }
    }
    public function verify(CrmQuote $quote): void
    {
        $order=$quote->paymentOrder;
        if ($order && $order->status!=='paid' && $order->payment_intent_id) $this->confirm($order,$this->stripe->retrieve($order->payment_intent_id));
    }
    public function confirm(CrmQuotePaymentOrder $order, array $intent): void
    {
        $amount=(int)round((float)$order->amount*100);
        if (!preg_match('/^pi_[A-Za-z0-9]+$/D',(string)($intent['id']??'')) || !$order->payment_started_at
            || ($order->payment_intent_id && $order->payment_intent_id!==$intent['id']) || $order->stripe_mode!==$this->mode()
            || (array_key_exists('livemode',$intent) && $intent['livemode'] !== ($order->stripe_mode === 'live'))
            || (int)($intent['amount']??-1)!==$amount || ($intent['currency']??null)!==strtolower($order->currency)
            || data_get($intent,'metadata.sefar_flow')!=='crm_quote' || data_get($intent,'metadata.quote_order')!==$order->uuid
            || (string)data_get($intent,'metadata.quote_id')!==(string)$order->crm_quote_id || (string)data_get($intent,'metadata.user_id')!==(string)$order->user_id)
            throw ValidationException::withMessages(['payment'=>'La referencia o el importe del pago no coincide con el presupuesto.']);
        if (($intent['status']??null)!=='succeeded') return;
        if ((int)($intent['amount_received']??-1)!==$amount) throw ValidationException::withMessages(['payment'=>'El importe recibido requiere revisión.']);
        DB::transaction(function () use ($order,$intent) {
            $quote=CrmQuote::whereKey($order->crm_quote_id)->lockForUpdate()->firstOrFail();
            $row=CrmQuotePaymentOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($row->status==='paid') return;
            if ($row->payment_intent_id && $row->payment_intent_id!==$intent['id']) abort(409);
            $invoice=app(ConfirmedPaymentInvoiceService::class)->getOrCreate($row->user_id,'stripe',$intent['id'],'quote-'.$row->uuid);
            $purchase=Compras::create(['id_user'=>$row->user_id,'servicio_id'=>$quote->servicio_id,'servicio_hs_id'=>$quote->servicio?->id_hubspot ?: $row->snapshot['service_name'],
                'source'=>'crm_quote','descripcion'=>$row->snapshot['title'],'pagado'=>1,'monto'=>$row->amount,'hash_factura'=>$invoice->hash_factura,'paid_at'=>now(),
                'metadata'=>['portal_record_kind'=>'quote_payment','display_currency'=>$row->currency,'gateway_reference'=>$intent['id'],
                    'crm_quote_id'=>$quote->id,'quote_number'=>$quote->quote_number,'quote_revision'=>$row->revision]]);
            $row->update(['payment_intent_id'=>$intent['id'],'status'=>'paid','paid_at'=>now(),'compra_id'=>$purchase->id,'factura_id'=>$invoice->id,'lease'=>null,'leased_until'=>null]);
            $quote->update(['status'=>'paid']);
            app(CrmQuoteDeliveryService::class)->stop($quote->profile,'paid');
            DB::afterCommit(function () use ($row): void {
                try { \App\Jobs\SendCrmQuoteReceipt::dispatch($row->id); } catch (\Throwable) {
                    // Reconciliation will dispatch a pending receipt; payment is already committed.
                }
            });
        });
    }
}
