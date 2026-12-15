<?php
namespace App\Services;
use App\Models\QuickPayment;
use Illuminate\Support\Facades\{DB, Mail};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class QuickPaymentCheckout
{
    public function __construct(private QuickPaymentStripeGateway $stripe) {}
    public function mode(): string { return preg_match('/^(?:sk|rk)_(live|test)_/',(string)config('services.stripe.secret'),$m)?$m[1]:'unknown'; }
    public function configured(): bool { return in_array($this->mode(),['live','test'],true) && \Illuminate\Support\Facades\Schema::hasTable('quick_payments') && \Illuminate\Support\Facades\Schema::hasColumns('quick_payments',['payment_concept','factura_id']); }
    public function begin(array $data): QuickPayment
    {
        abort_unless($this->configured(),503,'La pasarela no está disponible en este momento.');
        $minor=StripeMoney::minor($data['amount'],'EUR');
        if($minor<100||$minor>10000000)throw ValidationException::withMessages(['amount'=>'El importe debe estar entre 1 y 100.000 EUR.']);
        $payment=QuickPayment::firstOrCreate(['token_hash'=>hash('sha256',$data['request_key'])],[
            'payment_concept'=>$data['payment_concept'],'uuid'=>(string)Str::uuid(),'payer_name'=>$data['payer_name'],'payer_email'=>mb_strtolower($data['payer_email']),
            'amount_minor'=>$minor,'currency'=>'EUR','stripe_mode'=>$this->mode(),'checkout_started_at'=>now(),
        ]);
        abort_unless($payment->payer_name===$data['payer_name'] && $payment->payer_email===mb_strtolower($data['payer_email']) && $payment->amount_minor===$minor && ($payment->payment_concept===null || $payment->payment_concept===$data['payment_concept']),409,'La referencia ya corresponde a otro pago. Abre un formulario nuevo.');
        abort_unless($payment->stripe_mode===$this->mode(),409,'Este intento necesita revisión.');
        if($payment->checkout_session_id||$payment->status==='paid')return $payment;
        abort_if($payment->checkout_started_at->lt(now()->subHours(23)),409,'Este intento necesita revisión antes de volver a cobrar.');
        $session=$this->stripe->create([
            'mode'=>'payment','allowed_payment_method_types'=>['card'],'customer_email'=>$payment->payer_email,'client_reference_id'=>$payment->uuid,
            'metadata'=>['sefar_flow'=>'quick_payment','quick_payment'=>$payment->uuid],
            'payment_intent_data'=>['metadata'=>['sefar_flow'=>'quick_payment','quick_payment'=>$payment->uuid],'receipt_email'=>$payment->payer_email],
            'line_items'=>[['quantity'=>1,'price_data'=>['currency'=>'eur','unit_amount'=>$payment->amount_minor,'product_data'=>array_filter(['name'=>'Pago a Sefar Universal','description'=>$payment->payment_concept],fn($value)=>$value!==null)]]],
            'success_url'=>route('quick-payments.status',$data['request_key']),
            'cancel_url'=>route('quick-payments.status',$data['request_key']),
        ],'quick-payment:'.$payment->uuid);
        abort_unless(preg_match('/^cs_(?:test_|live_)?[A-Za-z0-9]+$/D',(string)($session['id']??'')) && ($session['livemode']??null)===($payment->stripe_mode==='live')
            && str_starts_with((string)($session['url']??''),'https://checkout.stripe.com/'),502,'No se pudo preparar el pago.');
        DB::transaction(function()use($payment,$session):void{
            $locked=QuickPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->checkout_session_id && $locked->checkout_session_id!==$session['id'],409);
            $locked->update(['checkout_session_id'=>$session['id'],'checkout_url'=>$session['url']]);
        });
        return $payment->fresh();
    }
    public function refresh(QuickPayment $payment): QuickPayment
    {
        if($payment->status==='paid')return $payment;
        if($payment->checkout_session_id && $payment->stripe_mode===$this->mode()) {
            $session=$this->stripe->retrieve($payment->checkout_session_id);
            $this->confirm($session);
            if(($session['status']??null)==='expired' && ($session['payment_status']??null)!=='paid') QuickPayment::whereKey($payment->id)->where('status','pending')->update(['status'=>'expired']);
        }
        return $payment->fresh();
    }
    /** Accept only objects returned by authenticated Stripe retrieval or a verified webhook. */
    public function confirm(array $session): bool
    {
        if(($session['object']??null)!=='checkout.session'||($session['payment_status']??null)!=='paid'||($session['status']??null)!=='complete'
            ||data_get($session,'metadata.sefar_flow')!=='quick_payment'||($session['livemode']??null)!==($this->mode()==='live'))return false;
        $payment=QuickPayment::where('checkout_session_id',$session['id']??'')->first();
        if(!$payment)return false;
        $valid=DB::transaction(function()use($payment,$session):bool{
            $row=QuickPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if($row->stripe_mode!==$this->mode()||data_get($session,'metadata.quick_payment')!==$row->uuid
                ||($session['client_reference_id']??null)!==$row->uuid||($session['amount_total']??null)!==$row->amount_minor
                ||strtoupper($session['currency']??'')!==$row->currency||!preg_match('/^pi_[A-Za-z0-9]+$/D',(string)($session['payment_intent']??'')))return false;
            if($row->status==='paid')return $row->payment_intent_id===$session['payment_intent'];
            $row->update(['status'=>'paid','paid_at'=>now(),'payment_intent_id'=>$session['payment_intent']]);return true;
        });
        // Notify the team after the HTTP response; the verified payment must not wait for SMTP.
        // The scheduled reconciler remains the fallback if the process stops or mail fails.
        if($valid && !$payment->fresh()->notification_sent_at) {
            try { \App\Jobs\SendQuickPaymentNotification::dispatchAfterResponse($payment->id); }
            catch (\Throwable $exception) { \Log::warning('Aviso de pago rápido pendiente.',['error_type'=>get_class($exception)]); }
        }
        return $valid;
    }
    public function notify(int $id): void
    {
        $payment=DB::transaction(function()use($id){
            $row=QuickPayment::whereKey($id)->lockForUpdate()->firstOrFail();
            if($row->status!=='paid'||$row->notification_sent_at||$row->notification_leased_until?->isFuture())return null;
            $row->update(['notification_leased_until'=>now()->addMinutes(5)]);return $row;
        });
        if(!$payment)return;
        try {
            Mail::to(TeamleaderPhasePaymentRecipients::ADDRESSES)->send(new \App\Mail\QuickPaymentReceived($payment));
            $payment->update(['notification_sent_at'=>now(),'notification_leased_until'=>null,'notification_failed'=>false]);
        } catch(\Throwable){$payment->update(['notification_leased_until'=>null,'notification_failed'=>true]);}
    }
}
