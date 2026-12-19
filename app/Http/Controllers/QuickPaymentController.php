<?php
namespace App\Http\Controllers;
use App\Models\QuickPayment;
use App\Services\QuickPaymentCheckout;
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
        return $this->privateResponse('quick-payments.form',['token'=>bin2hex(random_bytes(32)),'configured'=>$checkout->configured()]);
    }
    public function store(Request $request,QuickPaymentCheckout $checkout)
    {
        app(\App\Services\PublicRegistrationGuard::class)->validate($request->all(), ['payer_name'], 'payer_email');
        $data=$request->validate(['request_key'=>['required','regex:/^[a-f0-9]{64}$/D'],'payer_name'=>['required','string','max:150','not_regex:/[\x00-\x1F]/'],
            'payer_email'=>['required','email:rfc','max:254'],'payment_concept'=>['required','string','max:500','not_regex:/[<>\x00-\x1F\x7F]/u'],'amount'=>['required','string','regex:/^\d{1,6}(?:\.\d{1,2})?$/D']]);
        try {$payment=$checkout->begin($data);}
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
            return back()->withErrors(['payment'=>$message.' Referencia: '.$reference])->withInput($request->except('cf-turnstile-response'));
        }
        if($payment->status==='paid')return redirect()->route('quick-payments.status',$data['request_key']);
        return redirect()->away($payment->checkout_url);
    }
    public function status(string $token,QuickPaymentCheckout $checkout)
    {
        $payment=QuickPayment::where('token_hash',hash('sha256',$token))->firstOrFail();
        try {$payment=$checkout->refresh($payment);}catch(\Stripe\Exception\ApiErrorException){ /* A return URL cannot assert payment success. */ }
        return $this->privateResponse('quick-payments.status',compact('payment','token'));
    }
}
