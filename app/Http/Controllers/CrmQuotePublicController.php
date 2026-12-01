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
        $delivery=CrmQuoteDelivery::with('quote.profile','quote.client','quote.lead','quote.servicio')->where('token_hash',hash('sha256',$token))
            ->where('status','sent')->firstOrFail();
        if ($delivery->quote->client) app(\App\Services\ClientRestrictionService::class)->assertDeliverable($delivery->quote->client);
        app(\App\Services\ClientRestrictionService::class)->assertEmailDeliverable($delivery->recipient_email);
        return $delivery;
    }
    private function privateResponse($response)
    {
        return $response->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer')->header('X-Robots-Tag','noindex, nofollow');
    }
    public function show(Request $request, string $token)
    {
        $delivery=$this->delivery($token);
        if (!$request->isMethod('HEAD')) CrmQuoteDelivery::whereKey($delivery->id)->whereNull('viewed_at')->update(['viewed_at'=>now()]);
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
        if (!$request->isMethod('HEAD')) CrmQuoteDelivery::whereKey($delivery->id)->whereNull('pdf_downloaded_at')->update(['pdf_downloaded_at'=>now()]);
        return $this->privateResponse(response(app(\App\Services\CrmQuotePdf::class)->render($delivery->snapshot,route('quotes.public.pay',$token))))
            ->header('Content-Type','application/pdf')->header('Content-Disposition','attachment; filename="'.$delivery->snapshot['number'].'.pdf"');
    }
    public function response(Request $request,string $token,CrmQuoteDeliveryService $service)
    {
        $delivery=$this->delivery($token);
        abort_unless($delivery->revision===$delivery->quote->profile->revision,409,'Este presupuesto tiene una versión más reciente. Solicítela a Atención al Representado.');
        $data=$request->validate(['kind'=>['required',Rule::in(['interested','question','rejected','unsubscribed'])],'message'=>['nullable','string','max:3000']]);
        $service->response($delivery->quote,$data['kind'],$data['message']??null,$delivery->revision);
        return $this->privateResponse(redirect()->route('quotes.public.show',$token)->with('success','Gracias. Registramos su respuesta y detuvimos los recordatorios.'));
    }
    public function pay(Request $request,string $token,CrmQuoteCheckout $checkout)
    {
        $delivery=$this->delivery($token);
        if (!$request->user()) return $this->privateResponse(redirect()->guest(route('login')));
        $checkout->assertOwner($delivery->quote,$request->user());
        abort_unless($delivery->revision===$delivery->quote->profile->revision,409,'Solicite la versión vigente del presupuesto antes de pagar.');
        return $this->privateResponse(redirect()->route('quotes.client.show',$delivery->quote));
    }
    public function client(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        $checkout->assertOwner($quote,$request->user());
        $delivery=$quote->deliveries()->where('status','sent')->firstOrFail();
        $current=$delivery->revision===$quote->profile->revision;
        $snapshot=$quote->status==='paid'?$quote->paymentOrder->snapshot:$delivery->snapshot;
        $progress=$checkout->progress($quote);
        return $this->privateResponse(response()->view('crm.quotes.checkout',['quote'=>$quote,'snapshot'=>$snapshot,
            'progress'=>$progress,'payments'=>$quote->paymentOrders()->where('status','paid')->orderBy('id')->get(),
            'pending'=>$quote->activePaymentOrder,'configured'=>$checkout->configured(),
            'payable'=>$current && ($quote->servicio_id || $progress['paid_cents']>0) && in_array($quote->status,['sent','accepted','partially_paid'],true)
                && (!$quote->isExpired() || $progress['paid_cents']>0)]));
    }
    public function intent(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        $selection=$request->validate(['payment_option'=>['sometimes',Rule::in(['full','installment'])],
            'installment_amount'=>['nullable','required_if:payment_option,installment','regex:/^\d{1,7}(?:\.\d{1,2})?$/D'],
            'payment_key'=>['nullable','required_if:payment_option,installment','uuid']]);
        return $this->privateResponse(response()->json($checkout->begin($quote,$request->user(),$selection)));
    }
    public function complete(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        $checkout->assertOwner($quote,$request->user());
        $reference=$request->validate(['payment_reference'=>['nullable','uuid']])['payment_reference']??null;
        if ($reference) abort_unless($quote->paymentOrders()->where('uuid',$reference)->exists(),404);
        try { $order=$checkout->verify($quote,$reference); } catch (\Throwable) {
            if (!$request->expectsJson()) return redirect()->route('quotes.client.show',$quote)->with('error','Estamos comprobando el mismo pago. No vuelva a pagarlo.');
            return $this->privateResponse(response()->json(['paid'=>false,'message'=>'Estamos comprobando el mismo pago. No vuelva a pagarlo.'],503));
        }
        if (!$request->expectsJson()) return redirect()->route('quotes.client.show',$quote);
        return $this->privateResponse(response()->json($checkout->result($quote->fresh(),$order)));
    }
    public function cancelPayment(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        return $this->privateResponse(response()->json($checkout->cancel($quote,$request->user())));
    }
    public function receipt(Request $request,CrmQuote $quote,CrmQuoteCheckout $checkout)
    {
        $checkout->assertOwner($quote,$request->user());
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
