<?php
namespace App\Http\Controllers;
use App\Models\QuickPayment;
use App\Services\QuickPaymentCheckout;
use App\Services\QuickPaymentBankTransfer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
class QuickPaymentController extends Controller
{
    private function privateResponse($view,array $data)
    {
        return response()->view($view,$data)->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer')->header('X-Robots-Tag','noindex, nofollow');
    }
    public function create(QuickPaymentCheckout $checkout)
    {
        $hint = request()->query('servicio');
        return $this->privateResponse('quick-payments.form',['token'=>bin2hex(random_bytes(32)),
            'serviceHint' => is_string($hint) ? mb_substr($hint, 0, 150) : '',
            'configured'=>$checkout->configured() && $checkout->embeddedConfigured() && \Illuminate\Support\Facades\Schema::hasColumn('quick_payments', 'payment_details'),
            'stripeKey' => $checkout->embeddedConfigured() ? config('services.stripe.key') : null,
            'groupsEnabled' => \Illuminate\Support\Facades\Schema::hasTable('quick_payment_allocations'),
            'bankTransferConfigured' => app(QuickPaymentBankTransfer::class)->configured(),
        ]);
    }
    public function store(Request $request,QuickPaymentCheckout $checkout)
    {
        if ($response = \App\Support\BankPaymentInput::sanitize($request)) return $response;
        // Payments retain name/honeypot checks. Registration email exclusions must not prevent a charge.
        // Validate the payer email syntax below, independently of registration or COS membership.
        app(\App\Services\PublicRegistrationGuard::class)->validate($request->except('payer_email'), ['payer_name'], 'payer_email');
        $isTransfer = $request->input('payment_method') === 'bank_transfer';
        $data=$request->validate(['request_key'=>['required','regex:/^[a-f0-9]{64}$/D'],'payer_name'=>['required','string','max:150','not_regex:/[\x00-\x1F]/'],
            'payer_email'=>['required','email:rfc','max:254'],'payer_document'=>array_merge($isTransfer ? ['required'] : ['sometimes', 'required'], ['string','max:100','not_regex:/[<>\x00-\x1F\x7F]/u']),'payment_concept'=>['required_without:service_label','nullable','string','max:500','not_regex:/[<>\x00-\x1F\x7F]/u'],'amount'=>['required','string','regex:/^\d{1,6}(?:\.\d{1,2})?$/D'],
            'payment_method' => ['sometimes', 'required', 'in:stripe,bank_transfer'],
            'form_version' => [\Illuminate\Validation\Rule::requiredIf($isTransfer || $request->input('checkout_ui') === 'elements'), 'nullable', 'integer', 'in:2'],
            'checkout_ui' => [\Illuminate\Validation\Rule::excludeIf($isTransfer), 'nullable', 'in:elements'],
            'beneficiary_type' => ['required_if:form_version,2', 'nullable', 'in:self,other,group'],
            'beneficiary_name' => ['required_if:beneficiary_type,other', 'nullable', 'string', 'max:150', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'beneficiary_email' => ['required_if:beneficiary_type,other', 'nullable', 'email:rfc', 'max:254'],
            'beneficiary_passport' => [\Illuminate\Validation\Rule::requiredIf(fn () => (int) $request->input('form_version') === 2 && $request->input('beneficiary_type') !== 'group'), 'nullable', 'string', 'max:100', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'process_phase' => ['sometimes', 'nullable', 'string', 'max:100', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'beneficiaries' => ['required_if:beneficiary_type,group', 'prohibited_unless:beneficiary_type,group', 'array', 'min:2', 'max:10'],
            'beneficiaries.*' => ['array:name,email,passport,amount,process_phase'],
            'beneficiaries.*.name' => ['required', 'string', 'max:150', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'beneficiaries.*.email' => ['required', 'email:rfc', 'max:254'],
            'beneficiaries.*.passport' => ['required', 'string', 'max:100', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'beneficiaries.*.amount' => ['required', 'string', 'regex:/^\d{1,6}(?:\.\d{1,2})?$/D', 'not_regex:/^0+(?:\.0+)?$/D'],
            'beneficiaries.*.process_phase' => ['sometimes', 'nullable', 'string', 'max:100', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'service_label' => ['required_if:form_version,2', 'nullable', 'string', 'max:150', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'payment_kind' => ['required_if:form_version,2', 'nullable', 'in:full,deposit,installment'],
            'quote_reference' => ['nullable', 'string', 'max:100', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'currency' => ['exclude_unless:payment_method,bank_transfer', 'required', \Illuminate\Validation\Rule::in(array_keys(QuickPaymentBankTransfer::CURRENCIES))],
            'transfer_paid_on' => ['exclude_unless:payment_method,bank_transfer', 'required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'transfer_bank' => ['exclude_unless:payment_method,bank_transfer', 'required', 'string', 'max:150', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'transfer_reference' => ['exclude_unless:payment_method,bank_transfer', 'required', 'string', 'max:150', 'not_regex:/[<>\x00-\x1F\x7F]/u'],
            'transfer_notes' => ['exclude_unless:payment_method,bank_transfer', 'nullable', 'string', 'max:3000', 'not_regex:/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u'],
            'transfer_receipt' => ['exclude_unless:payment_method,bank_transfer', 'required', 'file', 'max:5120',
                'extensions:pdf,jpg,jpeg,png,gif,doc', 'mimetypes:application/pdf,image/jpeg,image/png,image/gif,application/msword'],
            'card_number' => ['prohibited'], 'cvc' => ['prohibited'], 'cvv' => ['prohibited'],
            'card' => ['prohibited'], 'payment_method_data' => ['prohibited'],
        ]);
        if (filled($data['beneficiary_type'] ?? null)) {
            abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('quick_payments', 'payment_details'), 503, 'El formulario de pago está en actualización. Inténtalo más tarde.');
            $self = $data['beneficiary_type'] === 'self';
            $group = $data['beneficiary_type'] === 'group';
            $data['payment_details'] = [
                'beneficiary_type' => $data['beneficiary_type'],
                'beneficiary_name' => $group ? null : ($self ? $data['payer_name'] : $data['beneficiary_name']),
                'beneficiary_email' => $group ? null : mb_strtolower(trim($self ? $data['payer_email'] : $data['beneficiary_email'])),
                'beneficiary_passport' => mb_strtoupper(trim($data['beneficiary_passport'] ?? '')),
                'service_label' => trim($data['service_label'] ?? ''),
                'payment_kind' => $data['payment_kind'] ?? null,
                'quote_reference' => trim($data['quote_reference'] ?? ''),
            ];
            if ($group) {
                abort_unless(\Illuminate\Support\Facades\Schema::hasTable('quick_payment_allocations'), 503, 'Los pagos para varias personas están en actualización.');
                $people = collect($data['beneficiaries'])->values()->map(function (array $person): array {
                    $details = [
                        'name' => trim($person['name']), 'email' => mb_strtolower(trim($person['email'])),
                        'passport' => mb_strtoupper(trim($person['passport'])),
                        'amount_minor' => \App\Services\StripeMoney::minor($person['amount'], 'EUR'),
                    ];
                    if (filled($person['process_phase'] ?? null)) {
                        $details['process_phase'] = trim($person['process_phase']);
                    }

                    return $details;
                });
                $identities = $people->map(fn ($person) => $person['email']."\0".$person['passport']);
                if ($identities->unique()->count() !== $people->count()) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['beneficiaries' => 'Cada beneficiario debe aparecer una sola vez.']);
                }
                if ($people->sum('amount_minor') !== \App\Services\StripeMoney::minor($data['amount'], 'EUR')) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['beneficiaries' => 'La suma de los importes por persona debe coincidir con el importe total.']);
                }
                $data['payment_details']['beneficiaries'] = $people->all();
            }
        }
        if (array_key_exists('payer_document', $data) || filled($data['process_phase'] ?? null)) {
            abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('quick_payments', 'payment_details'), 503, 'El formulario de pago está en actualización. Inténtalo más tarde.');
            if (array_key_exists('payer_document', $data)) {
                $data['payment_details']['payer_document'] = mb_strtoupper(trim($data['payer_document']));
            }
            if (($data['beneficiary_type'] ?? null) !== 'group' && filled($data['process_phase'] ?? null)) {
                $data['payment_details']['process_phase'] = trim($data['process_phase']);
            }
        }
        if (blank($data['payment_concept'] ?? null)) {
            $data['payment_concept'] = QuickPayment::descriptionFromDetails($data['payment_details'] ?? [
                'service_label' => $data['service_label'] ?? null,
                'payment_kind' => $data['payment_kind'] ?? null,
                'quote_reference' => $data['quote_reference'] ?? null,
            ]);
        }
        if ($isTransfer) {
            try {
                $payment = app(QuickPaymentBankTransfer::class)->declare($data, $request->file('transfer_receipt'));
            } catch (\League\Flysystem\FilesystemException $exception) {
                \Log::warning('No se pudo guardar la transferencia.', ['error_type' => $exception::class]);
                $message = 'No se pudo guardar el recibo. Conserva la referencia del formulario e inténtalo de nuevo.';
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message], 503)->header('Cache-Control', 'private, no-store');
                }

                return back()->withErrors(['transfer_receipt' => $message])->withInput($request->except(['transfer_receipt', 'cf-turnstile-response']));
            }
            if ($request->expectsJson()) {
                return response()->json(['status' => 'declared', 'reference' => $payment->uuid,
                    'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
                    'status_url' => route('quick-payments.status', $data['request_key'])])
                    ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
            }

            return redirect()->route('quick-payments.status', $data['request_key']);
        }
        $elements = ($data['checkout_ui'] ?? null) === 'elements';
        if ($elements) abort_unless($request->expectsJson(), 406);
        $resuming = $elements && QuickPayment::where('token_hash', hash('sha256', $data['request_key']))->whereNotNull('checkout_session_id')->exists();
        try {
            $payment=$checkout->begin($data, $elements ? 'elements' : 'hosted_page');
            if ($resuming) $payment = $checkout->refresh($payment);
            if ($elements) return $this->elementsResponse($payment, $data['request_key'], $checkout);
        }
        catch(\Stripe\Exception\ApiErrorException $exception){
            $reference=(string)Str::uuid();
            // Stripe messages/bodies may contain credentials, emails or request values.
            // Keep only bounded diagnostic identifiers, never the raw exception.
            $safeIdentifier=fn($value)=>is_string($value)&&preg_match('/^[A-Za-z0-9_\[\].-]{1,150}$/D',$value)?$value:null;
            \Illuminate\Support\Facades\Log::warning('Quick payment Stripe checkout failed',[
                'reference'=>$reference,'stripe_request_id'=>$safeIdentifier($exception->getRequestId()),
                'stripe_code'=>$safeIdentifier($exception->getStripeCode()),
                'stripe_param'=>$safeIdentifier($exception->getError()?->param),
                'http_status'=>$exception->getHttpStatus(),'exception_type'=>$exception::class,'mode'=>$checkout->mode(),
            ]);
            $retryable=$exception instanceof \Stripe\Exception\ApiConnectionException
                || $exception instanceof \Stripe\Exception\RateLimitException || $exception->getHttpStatus()>=500;
            $message=$retryable?'No se pudo conectar con Stripe. Intenta de nuevo con el mismo formulario.'
                :'Stripe no permitió crear el enlace. Administración debe revisar la pasarela.';
            if ($request->expectsJson()) return response()->json(['message' => $message.' Referencia: '.$reference], 502)->header('Cache-Control', 'private, no-store');
            return back()->withErrors(['payment'=>$message.' Referencia: '.$reference])->withInput($request->only(array_keys($data)));
        }
        if($payment->status==='paid')return redirect()->route('quick-payments.status',$data['request_key']);
        return redirect()->away($payment->checkout_url);
    }
    public function status(string $token,QuickPaymentCheckout $checkout)
    {
        $payment=QuickPayment::where('token_hash',hash('sha256',$token))->firstOrFail();
        if (! $payment->isBankTransfer()) {
            try {$payment=$checkout->refresh($payment);}catch(\Stripe\Exception\ApiErrorException){ /* A return URL cannot assert payment success. */ }
        }
        return $this->privateResponse('quick-payments.status',compact('payment','token'));
    }

    private function elementsResponse(QuickPayment $payment, string $token, QuickPaymentCheckout $checkout)
    {
        return response()->json([
            'status' => $payment->status, 'reference' => $payment->uuid,
            'client_secret' => $payment->status === 'pending' ? $checkout->elementsClientSecret($payment) : null,
            'token' => $token, 'payer' => ['name' => $payment->payer_name, 'email' => $payment->payer_email],
            'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
            'description' => $payment->payment_concept,
            'beneficiaries' => data_get($payment->payment_details, 'beneficiary_type') === 'group'
                ? collect(data_get($payment->payment_details, 'beneficiaries', []))->map(fn ($person) => ['name' => $person['name'], 'amount_minor' => $person['amount_minor']])->all()
                : [['name' => data_get($payment->payment_details, 'beneficiary_name', $payment->payer_name), 'amount_minor' => $payment->amount_minor]],
            'status_url' => route('quick-payments.state', $token),
            'resume_url' => route('quick-payments.session', $token),
            'cancel_url' => route('quick-payments.cancel', $token),
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function session(string $token, QuickPaymentCheckout $checkout)
    {
        $payment = QuickPayment::where('token_hash', hash('sha256', $token))->firstOrFail();
        abort_unless($checkout->embeddedConfigured() && $payment->checkout_ui === 'elements' && $payment->stripe_mode === $checkout->mode(), 409);
        try {
            $payment = $checkout->refresh($payment);
            return $this->elementsResponse($payment, $token, $checkout);
        } catch (\Stripe\Exception\ApiErrorException) {
            return response()->json(['message' => 'No pudimos recuperar este pago. Intenta comprobar su estado de nuevo.'], 503)->header('Cache-Control', 'private, no-store');
        }
    }

    public function state(string $token, QuickPaymentCheckout $checkout)
    {
        $payment = QuickPayment::where('token_hash', hash('sha256', $token))->firstOrFail();
        abort_unless($payment->stripe_mode === $checkout->mode(), 409);
        try { $payment = $checkout->refresh($payment); }
        catch (\Stripe\Exception\ApiErrorException) {
            return response()->json(['message' => 'Seguimos comprobando la confirmación de Stripe.'], 503)->header('Cache-Control', 'private, no-store')->header('Retry-After', '3');
        }
        return response()->json(['status' => $payment->status, 'reference' => $payment->uuid,
            'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
            'reconciliation_status' => $payment->reconciliation_status,
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function cancel(string $token, QuickPaymentCheckout $checkout)
    {
        $payment = QuickPayment::where('token_hash', hash('sha256', $token))->firstOrFail();
        try { $payment = $checkout->cancelElements($payment); }
        catch (\Stripe\Exception\ApiErrorException) {
            return response()->json(['message' => 'No se pudo cerrar el intento. Comprueba su estado antes de iniciar otro.'], 409)->header('Cache-Control', 'private, no-store');
        }
        return response()->json(['status' => $payment->status, 'request_key' => $payment->status === 'expired' ? bin2hex(random_bytes(32)) : null])
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
