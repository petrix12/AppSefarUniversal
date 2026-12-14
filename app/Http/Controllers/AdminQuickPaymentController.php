<?php
namespace App\Http\Controllers;
use App\Models\{QuickPayment,User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class AdminQuickPaymentController extends Controller
{
    public function listing(Request $request)
    {
        $data=$request->validate(['client_q'=>'nullable|string|max:100']);
        $query=trim($data['client_q']??'');
        $restrictions=app(\App\Services\ClientRestrictionService::class);
        $clients=mb_strlen($query)<2?collect():$restrictions->scopeVisible(User::query(),$request->user())->whereHas('roles',fn($q)=>$q->where('name','Cliente'))
            ->where(fn($q)=>$q->where('name','like','%'.addcslashes($query,'%_\\').'%')->orWhere('email','like','%'.addcslashes($query,'%_\\').'%'))
            ->orderBy('name')->limit(20)->get(['id','name','email']);
        $payments=QuickPayment::where('status','paid')->where('stripe_mode',app(\App\Services\QuickPaymentCheckout::class)->mode())->with(['matchedClient'=>fn($q)=>$restrictions->scopeVisible($q->getQuery(),$request->user())->select('id','name')])->latest('paid_at')->paginate(25)->withQueryString();
        return response()->view('admin.quick-payments.index',compact('payments','clients'))->header('Cache-Control','private, no-store');
    }
    public function match(Request $request,QuickPayment $payment)
    {
        $data=$request->validate(['client_id'=>'required|integer','note'=>'required|string|max:1000','payment_concept'=>'required|string|max:500']);
        abort_if(preg_match('/[<>\x00-\x1F\x7F]/u', $data['payment_concept']), 422, 'El concepto contiene caracteres no permitidos.');
        $client=app(\App\Services\ClientRestrictionService::class)->scopeVisible(User::query(),$request->user())->whereKey($data['client_id'])->whereHas('roles',fn($q)=>$q->where('name','Cliente'))->firstOrFail();
        app(\App\Services\ClientRestrictionService::class)->assertDeliverable($client);
        DB::transaction(function()use($payment,$data,$request):void{
            $row=QuickPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($row->stripe_mode==='live' && app(\App\Services\QuickPaymentCheckout::class)->mode()==='live',409,'Los pagos de prueba no se pueden vincular a expedientes reales.');
            abort_unless($row->status==='paid',409,'Solo se vinculan pagos confirmados por Stripe.');
            if($row->matched_client_id){
                abort_unless((int)$row->matched_client_id===(int)$data['client_id'],409,'Este pago ya fue vinculado a otro representado.');
            } else {
                $row->update(['matched_client_id'=>$data['client_id'],'matched_by'=>$request->user()->id,'matched_at'=>now(),'match_note'=>$data['note']]);
            }
            app(\App\Services\Payments\QuickPaymentInvoiceService::class)->createForMatch($row->id,(int)$data['client_id'],trim($data['payment_concept']));
        });
        return back()->with('success','Pago vinculado y comprobante creado en el COS.');
    }
}
