<?php
namespace App\Http\Controllers;
use App\Services\QuickPaymentCheckout;
use Illuminate\Http\Request;
class QuickPaymentWebhookController extends Controller
{
    public function __invoke(Request $request,QuickPaymentCheckout $checkout)
    {
        $secret=config('services.stripe.quick_payment_webhook_secret');
        if(blank($secret)||!$checkout->configured())return response()->json(['received'=>false],503);
        if(strlen($request->getContent())>1048576)return response()->json(['received'=>false],413);
        try{$event=\Stripe\Webhook::constructEvent($request->getContent(),$request->header('Stripe-Signature',''),$secret)->toArray();}
        catch(\Throwable){return response()->json(['received'=>false],400);}
        if(!empty($event['account'])||($event['livemode']??null)!==($checkout->mode()==='live'))return response()->json(['received'=>true]);
        if(in_array($event['type']??'',['checkout.session.completed','checkout.session.async_payment_succeeded'],true))$checkout->confirm($event['data']['object']??[]);
        return response()->json(['received'=>true]);
    }
}
