<?php
namespace App\Services;
use App\Models\QuickPayment;
use Illuminate\Support\Facades\{DB, Mail};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class QuickPaymentCheckout
{
    private array $createdSessions = [];
    public function __construct(private QuickPaymentStripeGateway $stripe) {}
    public function mode(): string { return preg_match('/^(?:sk|rk)_(live|test)_/',(string)config('services.stripe.secret'),$m)?$m[1]:'unknown'; }
    public function configured(): bool { return in_array($this->mode(),['live','test'],true) && \Illuminate\Support\Facades\Schema::hasTable('quick_payments') && \Illuminate\Support\Facades\Schema::hasColumns('quick_payments',['payment_concept','factura_id']); }
    public function embeddedConfigured(): bool
    {
        return $this->configured()
            && \Illuminate\Support\Facades\Schema::hasColumn('quick_payments', 'payment_details')
            && $this->stripePublicKeyMatchesMode()
            && \Illuminate\Support\Facades\Schema::hasColumn('quick_payments', 'checkout_ui');
    }
    private function stripePublicKeyMatchesMode(): bool
    {
        $mode = $this->mode();
        return preg_match('/^pk_(live|test)_/', (string) config('services.stripe.key'), $keyMode) === 1
            && $mode === ($keyMode[1] ?? null);
    }
    public function begin(array $data, string $uiMode = 'hosted_page'): QuickPayment
    {
        abort_unless(in_array($uiMode, ['hosted_page', 'elements'], true), 422);
        abort_unless($this->configured(),503,'La pasarela no está disponible en este momento.');
        if ($uiMode === 'elements') abort_unless($this->embeddedConfigured(), 503, 'El pago integrado no está disponible en este momento.');
        $minor=StripeMoney::minor($data['amount'],'EUR');
        if($minor<100||$minor>10000000)throw ValidationException::withMessages(['amount'=>'El importe debe estar entre 1 y 100.000 EUR.']);
        $attributes = [
            'payment_concept'=>$data['payment_concept'],'uuid'=>(string)Str::uuid(),'payer_name'=>$data['payer_name'],'payer_email'=>mb_strtolower($data['payer_email']),
            'amount_minor'=>$minor,'currency'=>'EUR','stripe_mode'=>$this->mode(),'checkout_started_at'=>now(),
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('quick_payments', 'checkout_ui')) $attributes['checkout_ui'] = $uiMode;
        if (isset($data['payment_details'])) $attributes['payment_details'] = $data['payment_details'];
        $payment=QuickPayment::firstOrCreate(['token_hash'=>hash('sha256',$data['request_key'])], $attributes);
        abort_if($payment->isBankTransfer(), 409, 'La referencia ya corresponde a una transferencia declarada. Abre un formulario nuevo.');
        abort_unless($payment->payer_name===$data['payer_name'] && $payment->payer_email===mb_strtolower($data['payer_email']) && $payment->amount_minor===$minor && ($payment->payment_concept===null || $payment->payment_concept===$data['payment_concept']),409,'La referencia ya corresponde a otro pago. Abre un formulario nuevo.');
        // Verified Stripe enrichment is not part of the submitted form identity.
        $submittedDetails = \Illuminate\Support\Arr::except($payment->payment_details ?? [], ['stripe_accounting']);
        abort_unless($submittedDetails === ($data['payment_details'] ?? []), 409, 'La referencia ya corresponde a otro beneficiario o servicio. Abre un formulario nuevo.');
        if (\Illuminate\Support\Facades\Schema::hasColumn('quick_payments', 'checkout_ui')) {
            abort_unless($payment->checkout_ui === $uiMode, 409, 'La referencia ya corresponde a otra forma de pago. Abre un formulario nuevo.');
        } elseif ($uiMode === 'elements') abort(503, 'El pago integrado no está disponible en este momento.');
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
        if (($details['beneficiary_type'] ?? null) === 'group' && is_array($details['beneficiaries'] ?? null)) {
            $beneficiaries = array_slice(array_values($details['beneficiaries']), 0, 10);
            $metadata['beneficiary_count'] = (string) count($beneficiaries);
            foreach ($beneficiaries as $index => $beneficiary) {
                if (! is_array($beneficiary)) continue;
                $number = $index + 1;
                foreach (['name' => 'name', 'email' => 'email', 'amount_minor' => 'amount_minor'] as $field => $key) {
                    $value = $beneficiary[$field] ?? null;
                    if ($value !== null && $value !== '') $metadata["beneficiary_{$number}_{$key}"] = (string) $value;
                }
            }
        }
        $payload = [
            'mode'=>'payment','allowed_payment_method_types'=>['card'],'customer_email'=>$payment->payer_email,'client_reference_id'=>$payment->uuid,
            'billing_address_collection' => 'required', 'customer_creation' => 'always',
            'metadata'=>$metadata,
            'payment_intent_data'=>['metadata'=>$metadata,'receipt_email'=>$payment->payer_email],
            'line_items'=>[['quantity'=>1,'price_data'=>['currency'=>'eur','unit_amount'=>$payment->amount_minor,'product_data'=>array_filter(['name'=>'Pago a Sefar Universal','description'=>$payment->payment_concept],fn($value)=>$value!==null)]]],
        ];
        if ($uiMode === 'elements') {
            $payload['ui_mode'] = 'elements';
            $payload['return_url'] = route('quick-payments.status', $data['request_key']);
            $payload['adaptive_pricing'] = ['enabled' => false];
        } else {
            $payload['success_url'] = route('quick-payments.status', $data['request_key']);
            $payload['cancel_url'] = route('quick-payments.status', $data['request_key']);
        }
        $session=$this->stripe->create($payload,'quick-payment:'.$payment->uuid);
        $valid = preg_match('/^cs_(?:test_|live_)?[A-Za-z0-9]+$/D',(string)($session['id']??''))
            && ($session['livemode']??null)===($payment->stripe_mode==='live');
        if ($uiMode === 'elements') {
            $valid = $valid && ($session['object'] ?? null) === 'checkout.session'
                && ($session['ui_mode'] ?? null) === 'elements'
                && ($session['status'] ?? null) === 'open'
                && is_string($session['client_secret'] ?? null) && $session['client_secret'] !== ''
                && str_starts_with($session['client_secret'], (string) $session['id'].'_secret_')
                && data_get($session, 'metadata.quick_payment') === $payment->uuid
                && ($session['client_reference_id'] ?? null) === $payment->uuid
                && ($session['amount_total'] ?? null) === $payment->amount_minor
                && strtoupper((string) ($session['currency'] ?? '')) === $payment->currency
                && (($session['url'] ?? null) === null);
        } else {
            $valid = $valid && str_starts_with((string)($session['url']??''),'https://checkout.stripe.com/');
        }
        abort_unless($valid,502,'No se pudo preparar el pago.');
        if ($uiMode === 'elements') $this->createdSessions[$payment->id] = $session;
        DB::transaction(function()use($payment,$session):void{
            $locked=QuickPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->checkout_session_id && $locked->checkout_session_id!==$session['id'],409);
            $locked->update(['checkout_session_id'=>$session['id'],'checkout_url'=>$session['url']]);
        });
        return $payment->fresh();
    }
    /** Return a validated Elements client secret from an authenticated Stripe response. */
    public function elementsClientSecret(QuickPayment $payment): string
    {
        abort_unless($payment->checkout_ui === 'elements' && $payment->checkout_session_id, 409);
        abort_unless($payment->stripe_mode === $this->mode(), 409);
        $session = $this->createdSessions[$payment->id] ?? $this->stripe->retrieve($payment->checkout_session_id, true);
        $valid = ($session['object'] ?? null) === 'checkout.session'
            && ($session['id'] ?? null) === $payment->checkout_session_id
            && ($session['ui_mode'] ?? null) === 'elements'
            && ($session['livemode'] ?? null) === ($payment->stripe_mode === 'live')
            && data_get($session, 'metadata.sefar_flow') === 'quick_payment'
            && data_get($session, 'metadata.quick_payment') === $payment->uuid
            && ($session['client_reference_id'] ?? null) === $payment->uuid
            && ($session['amount_total'] ?? null) === $payment->amount_minor
            && strtoupper((string) ($session['currency'] ?? '')) === $payment->currency
            && ($session['status'] ?? null) === 'open'
            && is_string($session['client_secret'] ?? null) && $session['client_secret'] !== ''
            && str_starts_with($session['client_secret'], $payment->checkout_session_id.'_secret_');
        abort_unless($valid, 502, 'No se pudo preparar el pago.');
        return $session['client_secret'];
    }
    /** Expire an Elements session only after retrieving its authoritative Stripe state. */
    public function cancelElements(QuickPayment $payment): QuickPayment
    {
        abort_unless($payment->checkout_ui === 'elements' && $payment->checkout_session_id, 409);
        abort_unless($payment->stripe_mode === $this->mode(), 409);
        if ($payment->status === 'expired' || $payment->status === 'paid') return $payment;
        $payment = $this->refresh($payment);
        if ($payment->status === 'paid' || $payment->status === 'expired') return $payment;
        abort_unless($payment->status === 'pending', 409);

        $expired = $this->stripe->expire($payment->checkout_session_id, true);
        abort_unless(($expired['object'] ?? null) === 'checkout.session'
            && ($expired['id'] ?? null) === $payment->checkout_session_id
            && ($expired['livemode'] ?? null) === ($payment->stripe_mode === 'live')
            && ($expired['status'] ?? null) === 'expired', 502, 'No se pudo cancelar el intento de pago.');

        DB::transaction(function () use ($payment): void {
            $row = QuickPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($row->status === 'pending') $row->update(['status' => 'expired']);
        });
        return $payment->fresh();
    }
    public function refresh(QuickPayment $payment): QuickPayment
    {
        if ($payment->isBankTransfer()) return $payment->fresh();
        if($payment->status==='paid') {
            $this->reconcile($payment->id);
            return $payment->fresh();
        }
        if($payment->checkout_session_id && $payment->stripe_mode===$this->mode()) {
            $session=$payment->checkout_ui === 'elements'
                ? $this->stripe->retrieve($payment->checkout_session_id, true)
                : $this->stripe->retrieve($payment->checkout_session_id);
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
            if ($row->isBankTransfer()) return false;
            if($row->stripe_mode!==$this->mode()||data_get($session,'metadata.quick_payment')!==$row->uuid
                ||($session['client_reference_id']??null)!==$row->uuid||($session['amount_total']??null)!==$row->amount_minor
                ||strtoupper($session['currency']??'')!==$row->currency||!preg_match('/^pi_[A-Za-z0-9]+$/D',(string)($session['payment_intent']??'')))return false;
            if($row->status==='paid')return $row->payment_intent_id===$session['payment_intent'];
            $details = $row->payment_details ?? [];
            // Store only accounting fields from the verified session, encrypted with the form details.
            $details['stripe_accounting'] = [
                'customer_id' => is_string($session['customer'] ?? null) ? $session['customer'] : null,
                'name' => data_get($session, 'customer_details.name'),
                'email' => data_get($session, 'customer_details.email'),
                'address' => array_intersect_key((array) data_get($session, 'customer_details.address', []), array_flip(['line1', 'line2', 'city', 'state', 'postal_code', 'country'])),
            ];
            $attributes = ['status' => 'paid', 'paid_at' => now(), 'payment_intent_id' => $session['payment_intent']];
            if (\Illuminate\Support\Facades\Schema::hasColumn('quick_payments', 'payment_details')) {
                $attributes['payment_details'] = $details;
            }
            $row->update($attributes);return true;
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
            if($row->isBankTransfer()||$row->status!=='paid'||$row->notification_sent_at||$row->notification_leased_until?->isFuture())return null;
            $row->update(['notification_leased_until'=>now()->addMinutes(5)]);return $row;
        });
        if(!$payment)return;
        try {
            $payment = app(QuickPaymentAccounting::class)->enrich($payment);
            Mail::to(array_values(array_unique(array_merge(TeamleaderPhasePaymentRecipients::ADDRESSES, ['contabilidad@sefarvzla.com']))))->send(new \App\Mail\QuickPaymentReceived($payment));
            $payment->update(['notification_sent_at'=>now(),'notification_leased_until'=>null,'notification_failed'=>false]);
        } catch(\Throwable){$payment->update(['notification_leased_until'=>null,'notification_failed'=>true]);}
    }
}
