<?php
namespace App\Http\Controllers;
use App\Models\CrmQuotePaymentOrder;
use App\Services\CrmQuoteCheckout;
use Illuminate\Http\Request;
class CrmQuoteStripeWebhookController extends Controller
{
    public function __invoke(Request $request,CrmQuoteCheckout $checkout)
    {
        $secret=config('services.stripe.quote_webhook_secret');
        if (blank($secret)) return response()->json(['received'=>false],503);
        try { $event=\Stripe\Webhook::constructEvent($request->getContent(),$request->header('Stripe-Signature',''),$secret); }
        catch (\Throwable) { return response()->json(['received'=>false],400); }
        if ($event->type!=='payment_intent.succeeded' || filled($event->account??null)) return response()->json(['received'=>true]);
        if (in_array($checkout->mode(),['live','test'],true) && ($event->livemode??null)!==($checkout->mode()==='live')) return response()->json(['received'=>true]);
        $intent=$event->data->object->toArray();
        if (($intent['object']??null)!=='payment_intent' || data_get($intent,'metadata.sefar_flow')!=='crm_quote') return response()->json(['received'=>true]);
        $order=CrmQuotePaymentOrder::where('uuid',data_get($intent,'metadata.quote_order'))->first();
        if (!$order) return response()->json(['received'=>true]);
        $checkout->confirm($order,$intent);
        return response()->json(['received'=>true]);
    }
}
