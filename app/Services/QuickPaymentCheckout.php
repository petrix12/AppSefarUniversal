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
        $attributes = [
            'payment_concept'=>$data['payment_concept'],'uuid'=>(string)Str::uuid(),'payer_name'=>$data['payer_name'],'payer_email'=>mb_strtolower($data['payer_email']),
            'amount_minor'=>$minor,'currency'=>'EUR','stripe_mode'=>$this->mode(),'checkout_started_at'=>now(),
        ];
        if (isset($data['payment_details'])) $attributes['payment_details'] = $data['payment_details'];
        $payment=QuickPayment::firstOrCreate(['token_hash'=>hash('sha256',$data['request_key'])], $attributes);
        abort_unless($payment->payer_name===$data['payer_name'] && $payment->payer_email===mb_strtolower($data['payer_email']) && $payment->amount_minor===$minor && ($payment->payment_concept===null || $payment->payment_concept===$data['payment_concept']),409,'La referencia ya corresponde a otro pago. Abre un formulario nuevo.');
        abort_unless(($payment->payment_details ?? null) === ($data['payment_details'] ?? null), 409, 'La referencia ya corresponde a otro beneficiario o servicio. Abre un formulario nuevo.');
        abort_unless($payment->stripe_mode===$this->mode(),409,'Este intento necesita revisión.');
        if($payment->checkout_session_id||$payment->status==='paid')return $payment;
        abort_if($payment->checkout_started_at->lt(now()->subHours(23)),409,'Este intento necesita revisión antes de volver a cobrar.');
        $details = $payment->payment_details ?? [];
        // These fields reach PaymentIntent as well as Checkout for existing Stripe/n8n automations.
        // The beneficiary's passport remains encrypted in the App; it is never sent to Stripe metadata.
        $metadata = array_filter([
            'sefar_flow' => 'quick_payment', 'quick_payment' => $payment->uuid,
            'payment_concept' => $payment->payment_concept,
            'beneficiary_type' => $details['beneficiary_type'] ?? null,
            'beneficiary_name' => $details['beneficiary_name'] ?? null,
            'beneficiary_email' => $details['beneficiary_email'] ?? null,
            'service_label' => $details['service_label'] ?? null,
            'payment_kind' => $details['payment_kind'] ?? null,
            'quote_reference' => $details['quote_reference'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');
        $session=$this->stripe->create([
            'mode'=>'payment','allowed_payment_method_types'=>['card'],'customer_email'=>$payment->payer_email,'client_reference_id'=>$payment->uuid,
            'metadata'=>$metadata,
            'payment_intent_data'=>['metadata'=>$metadata,'receipt_email'=>$payment->payer_email],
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
        if($payment->status==='paid') {
            $this->reconcile($payment->id);
            return $payment->fresh();
        }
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
        if ($valid) $this->reconcile($payment->id);
        // Notify the team after the HTTP response; the verified payment must not wait for SMTP.
        // The scheduled reconciler remains the fallback if the process stops or mail fails.
        if($valid && !$payment->fresh()->notification_sent_at) {
            try { \App\Jobs\SendQuickPaymentNotification::dispatchAfterResponse($payment->id); }
            catch (\Throwable $exception) { \Log::warning('Aviso de pago rápido pendiente.',['error_type'=>get_class($exception)]); }
        }
        return $valid;
    }
    public function reconcile(int $id): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('quick_payments', 'payment_details')) return;
        try {
            app(\App\Services\Payments\QuickPaymentReconciliation::class)->reconcile($id);
        } catch (\Throwable $exception) {
            QuickPayment::whereKey($id)->update(['reconciliation_status' => 'failed', 'reconciliation_checked_at' => now()]);
            \Log::warning('Quick payment COS reconciliation pending.', ['payment_id' => $id, 'error_type' => $exception::class]);
        }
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
