<?php
namespace App\Http\Controllers;

use App\Models\{CrmQuote, CrmQuoteDelivery};
use App\Services\{CrmQuoteTemplates, CrmQuoteCheckout, CrmQuoteDeliveryService};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CrmQuotePublicController extends Controller
{
    private function delivery(string $token): CrmQuoteDelivery
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D',$token),404);
        $delivery=CrmQuoteDelivery::with('quote.profile','quote.client','quote.lead','quote.servicio')
            ->whereHas('quote')->where('token_hash',hash('sha256',$token))
            ->where('status','sent')->firstOrFail();
        if ($delivery->quote->client) app(\App\Services\ClientRestrictionService::class)->assertDeliverable($delivery->quote->client);
        app(\App\Services\ClientRestrictionService::class)->assertEmailDeliverable($delivery->recipient_email);
        return $delivery;
    }
    private function privateResponse($response)
    {
        return $response->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer')->header('X-Robots-Tag','noindex, nofollow');
    }

    private function recordView(Request $request, CrmQuoteDelivery $delivery): void
    {
        if ($this->trackable($request)) {
            CrmQuoteDelivery::whereKey($delivery->id)->whereNull('viewed_at')->update(['viewed_at' => now()]);
            app(\App\Services\CrmQuoteAutomationService::class)->activity($delivery);
        }
    }
    private function trackable(Request $request): bool
    {
        return !$request->isMethod('HEAD') && (!$request->user() || $request->user()->hasRole('Cliente'))
            && !preg_match('/(?:bot|crawler|scanner|preview|proofpoint|barracuda|mimecast)/i',(string)$request->userAgent());
    }

    public function show(Request $request, string $token)
    {
        $delivery=$this->delivery($token);
        $this->recordView($request, $delivery);
        return $this->privateResponse(response()->view('crm.quotes.public', ['delivery'=>$delivery,'quote'=>$delivery->quote,'snapshot'=>$delivery->snapshot,
            'payUrl'=>route('quotes.public.pay',$token),'pdf'=>false]));
    }
    public function pixel(Request $request, string $token)
    {
        $delivery=$this->delivery($token);
        if (!$request->isMethod('HEAD')) CrmQuoteDelivery::whereKey($delivery->id)->whereNull('opened_at')->update(['opened_at'=>now()]);
        return $this->privateResponse(response(base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=='),200,['Content-Type'=>'image/gif']));
    }
    public function pdf(Request $request, string $token)
    {
        $delivery=$this->delivery($token);
        if ($this->trackable($request)) CrmQuoteDelivery::whereKey($delivery->id)->whereNull('pdf_downloaded_at')->update(['pdf_downloaded_at'=>now()]);
        if ($this->trackable($request)) app(\App\Services\CrmQuoteAutomationService::class)->activity($delivery);
        return $this->privateResponse(response(app(\App\Services\CrmQuotePdf::class)->render($delivery->snapshot,route('quotes.public.pay',$token))))
            ->header('Content-Type','application/pdf')->header('Content-Disposition','attachment; filename="'.$delivery->snapshot['number'].'.pdf"');
    }
    public function response(Request $request,string $token,CrmQuoteDeliveryService $service)
    {
        $delivery=$this->delivery($token);
        abort_unless($delivery->revision===$delivery->quote->profile->revision,409,'Este presupuesto tiene una versión más reciente. Solicítela a Atención al Representado.');
        $data=$request->validate(['kind'=>['required',Rule::in(['interested','question','rejected','unsubscribed'])],'message'=>['nullable','string','max:3000'],'response_key'=>['nullable','uuid']]);
        $service->response($delivery->quote,$data['kind'],$data['message']??null,$delivery->revision,true,$data['response_key']??null);
        return $this->privateResponse(redirect()->route('quotes.public.show',$token)->with('success','Gracias. Registramos su respuesta y detuvimos los recordatorios.'));
    }

    private function unsubscribeDelivery(string $token): CrmQuoteDelivery
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D',$token),404);
        // A recipient must be able to opt out even when the related account is restricted or the quote was archived.
        return CrmQuoteDelivery::where('token_hash',hash('sha256',$token))->where('status','sent')->firstOrFail();
    }

    public function unsubscribeForm(string $token)
    {
        $delivery=$this->unsubscribeDelivery($token);
        return $this->privateResponse(response()->view('crm.quotes.unsubscribe',['delivery'=>$delivery,'token'=>$token,'done'=>false]));
    }

    public function unsubscribe(string $token, \App\Services\CrmQuoteEmailPreferences $preferences)
    {
        $delivery=$this->unsubscribeDelivery($token);
        $preferences->unsubscribe($delivery);
        return $this->privateResponse(response()->view('crm.quotes.unsubscribe',['delivery'=>$delivery,'token'=>$token,'done'=>true]));
    }
    public function pay(Request $request,string $token,CrmQuoteCheckout $checkout)
    {
        $delivery=$this->delivery($token);
        $checkout->assertDelivery($delivery->quote,$delivery);
        $this->recordView($request, $delivery);
        return $this->checkoutResponse($delivery->quote,$checkout,$delivery,$token);
    }
    public function publicIntent(Request $request,string $token,CrmQuoteCheckout $checkout)
    {
        $delivery=$this->delivery($token);
        return $this->privateResponse(response()->json($checkout->begin($delivery->quote,null,$this->paymentSelection($request),$delivery)));
    }
    public function publicCancelPayment(Request $request,string $token,CrmQuoteCheckout $checkout)
    {
        $delivery=$this->delivery($token);
        return $this->privateResponse(response()->json($checkout->cancel($delivery->quote,null,$delivery)));
    }
    public function publicComplete(Request $request,string $token,CrmQuoteCheckout $checkout)
    {
        $delivery=$this->delivery($token);
        $checkout->assertDelivery($delivery->quote,$delivery);
        return $this->completeResponse($request,$delivery->quote,$checkout,route('quotes.public.pay',$token));
    }
    public function publicReceipt(Request $request,string $token,CrmQuoteCheckout $checkout)
    {
        $delivery=$this->delivery($token);
        $checkout->assertDelivery($delivery->quote,$delivery);
        return $this->receiptResponse($request,$delivery->quote);
    }
    public function client(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        $checkout->assertOwner($quote,$request->user());
        $delivery=$quote->deliveries()->where('status','sent')->firstOrFail();
        return $this->checkoutResponse($quote,$checkout,$delivery);
    }
    private function checkoutResponse(CrmQuote $quote,CrmQuoteCheckout $checkout,CrmQuoteDelivery $delivery,?string $publicToken=null)
    {
        $current=$delivery->revision===$quote->profile->revision;
        $snapshot=$quote->status==='paid'?$quote->paymentOrder->snapshot:$delivery->snapshot;
        $progress=$checkout->progress($quote);
        return $this->privateResponse(response()->view('crm.quotes.checkout',['quote'=>$quote,'snapshot'=>$snapshot,
            'progress'=>$progress,'payments'=>$quote->paymentOrders()->where('status','paid')->orderBy('id')->get(),'publicToken'=>$publicToken,
            'pending'=>$quote->activePaymentOrder,'configured'=>$checkout->configured(),
            'payable'=>$current && $quote->currency==='EUR' && ($quote->servicio_id || $progress['paid_cents']>0) && in_array($quote->status,['sent','accepted','partially_paid'],true)
                && (!$quote->isExpired() || $progress['paid_cents']>0)]));
    }
    public function intent(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        return $this->privateResponse(response()->json($checkout->begin($quote,$request->user(),$this->paymentSelection($request))));
    }
    private function paymentSelection(Request $request): array
    {
        return $request->validate(['payment_option'=>['sometimes',Rule::in(['full','installment'])],
            'installment_amount'=>['nullable','required_if:payment_option,installment','regex:/^\d{1,7}(?:\.\d{1,2})?$/D'],
            'payment_key'=>['nullable','required_if:payment_option,installment','uuid']]);
    }
    public function complete(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        $checkout->assertOwner($quote,$request->user());
        return $this->completeResponse($request,$quote,$checkout,route('quotes.client.show',$quote));
    }
    private function completeResponse(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout,string $returnUrl)
    {
        $reference=$request->validate(['payment_reference'=>['nullable','uuid']])['payment_reference']??null;
        if ($reference) abort_unless($quote->paymentOrders()->where('uuid',$reference)->exists(),404);
        try { $order=$checkout->verify($quote,$reference); } catch (\Throwable) {
            if (!$request->expectsJson()) return $this->privateResponse(redirect()->to($returnUrl)->with('error','Estamos comprobando el mismo pago. No vuelva a pagarlo.'));
            return $this->privateResponse(response()->json(['paid'=>false,'message'=>'Estamos comprobando el mismo pago. No vuelva a pagarlo.'],503));
        }
        if (!$request->expectsJson()) return $this->privateResponse(redirect()->to($returnUrl));
        return $this->privateResponse(response()->json($checkout->result($quote->fresh(),$order)));
    }
    public function cancelPayment(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        return $this->privateResponse(response()->json($checkout->cancel($quote,$request->user())));
    }
    public function receipt(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        $checkout->assertOwner($quote,$request->user());
        return $this->receiptResponse($request,$quote);
    }
    private function receiptResponse(Request $request,CrmQuote $quote)
    {
        $id=$request->validate(['payment'=>['nullable','integer','min:1']])['payment']??null;
        $order=$quote->paymentOrders()->where('status','paid')->when($id,fn ($q)=>$q->whereKey($id))->latest('id')->firstOrFail();
        return $this->privateResponse(response(app(\App\Services\CrmQuotePdf::class)->receipt($order)))
            ->header('Content-Type','application/pdf')->header('Content-Disposition','attachment; filename="Comprobante-'.$quote->quote_number.'-'.$order->id.'.pdf"');
    }
    public function listing(Request $request)
    {
        abort_unless($request->user()->hasRole('Cliente'),403);
        $user = $request->user();
        $quotes = CrmQuote::where(function ($q) use ($user) {
            $q->where('client_id',$user->id);
            if ($user->email_verified_at) $q->orWhere(fn ($lead) => $lead->whereNull('client_id')->whereHas('lead',fn ($l)=>$l->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($user->email))])));
        })->whereHas('deliveries',fn ($q)=>$q->where('status','sent'))->with('latestSentDelivery','paymentOrder','profile')->latest()->paginate(20);
        return $this->privateResponse(response()->view('crm.quotes.client-index',compact('quotes')));
    }
}
