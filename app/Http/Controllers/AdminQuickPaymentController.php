<?php
namespace App\Http\Controllers;
use App\Models\{CrmQuote,QuickPayment,User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
class AdminQuickPaymentController extends Controller
{
    public function export(Request $request, \App\Services\QuickPaymentReport $report)
    {
        abort_unless($request->user() && ! $request->user()->hasRole('Cliente') && $request->user()->can('admin.payments'), 403);
        return response()->streamDownload(function () use ($request, $report): void {
            $output = fopen('php://output', 'w');
            $header = false;
            foreach ($report->query($request->user())->orderBy('id')->limit(10000)->cursor() as $payment) {
                $row = $report->row($payment);
                if (! $header) { fputcsv($output, array_keys($row), ',', '"', ''); $header = true; }
                $values = array_map(function ($value) {
                    $value = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : (string) $value;
                    return preg_match('/^\s*[=+\-@]|^[\t\r\n]/u', $value) ? "'".$value : $value;
                }, array_values($row));
                fputcsv($output, $values, ',', '"', '');
            }
            fclose($output);
        }, 'banca-online-pagos.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
    public function listing(Request $request)
    {
        $data=$request->validate(['client_q'=>'nullable|string|max:100', 'payment_method' => 'nullable|in:stripe,bank_transfer']);
        $query=trim($data['client_q']??'');
        $restrictions=app(\App\Services\ClientRestrictionService::class);
        $clients=mb_strlen($query)<2?collect():$restrictions->scopeVisible(User::query(),$request->user())->whereHas('roles',fn($q)=>$q->where('name','Cliente'))
            ->where(fn($q)=>$q->where('name','like','%'.addcslashes($query,'%_\\').'%')->orWhere('email','like','%'.addcslashes($query,'%_\\').'%'))
            ->orderBy('name')->limit(20)->get(['id','name','email']);
        $canLinkQuotes=$request->user()->can('administrador') && Schema::hasTable('crm_quotes')
            && Schema::hasTable('crm_quote_payment_orders') && Schema::hasColumn('crm_quote_payment_orders','recorded_by_user_id');
        $with=['matchedClient'=>fn($q)=>$restrictions->scopeVisible($q->getQuery(),$request->user())->select('id','name')];
        if ($canLinkQuotes) $with[]='quotePayment.quote:id,quote_number';
        $with[] = 'invoice.compras';
        if (Schema::hasTable('quick_payment_allocations')) {
            $with[] = 'allocations.invoice.compras';
            $with['allocations.matchedClient'] = fn ($query) => $restrictions->scopeVisible($query->getQuery(), $request->user())->select('id', 'name');
        }
        $canReviewTransfers = $restrictions->canReview($request->user())
            && app(\App\Services\QuickPaymentBankTransfer::class)->configured();
        $method = $data['payment_method'] ?? null;
        abort_if($method === 'bank_transfer' && ! $canReviewTransfers, 403);
        $paymentsQuery = QuickPayment::where(function ($query) use ($canReviewTransfers, $method): void {
            $query->where(function ($card) use ($method): void {
                $card->where('status', 'paid')->where('stripe_mode', app(\App\Services\QuickPaymentCheckout::class)->mode());
                if ($method === 'bank_transfer') $card->whereRaw('1 = 0');
            });
            if ($canReviewTransfers && $method !== 'stripe') {
                $query->orWhere(fn ($transfer) => $transfer->where('payment_method', 'bank_transfer')->where('status', 'declared'));
            }
        });
        $payments = $paymentsQuery->with($with)->orderByRaw('COALESCE(paid_at, created_at) DESC')->orderByDesc('id')->paginate(25)->withQueryString();
        $ids=$clients->pluck('id')->merge($payments->getCollection()->map(fn($p)=>$p->matchedClient?->id)->filter())->unique()->all();
        $quoteOptions=collect();
        if ($canLinkQuotes && $ids) {
            $quoteOptions=CrmQuote::whereIn('client_id',$ids)->where('currency','EUR')->whereIn('status',['sent','accepted','partially_paid','expired'])
                ->with('client:id,name','profile','latestSentDelivery')
                ->withSum(['paymentOrders as paid_total'=>fn($q)=>$q->where('status','paid')],'amount')->orderByDesc('id')->get()
                ->filter(fn($q)=>$q->profile && $q->latestSentDelivery && $q->latestSentDelivery->revision===$q->profile->revision
                    && \App\Support\QuoteMoney::cents($q->total)>\App\Support\QuoteMoney::cents($q->paid_total ?: 0))
                ->map(fn($q)=>['id'=>$q->id,'client_id'=>$q->client_id,'client_name'=>$q->client?->name,
                    'number'=>$q->quote_number,'balance'=>\App\Support\QuoteMoney::cents($q->total)-\App\Support\QuoteMoney::cents($q->paid_total ?: 0)]);
        }
        return response()->view('admin.quick-payments.index',compact('payments','clients','quoteOptions','canLinkQuotes', 'canReviewTransfers'))->header('Cache-Control','private, no-store');
    }
    public function match(Request $request,QuickPayment $payment)
    {
        abort_if(data_get($payment->payment_details, 'beneficiary_type') === 'group', 409, 'Selecciona la asignación de cada beneficiario para conciliar este pago.');
        $data=$request->validate(['client_id'=>'required|integer','quote_id'=>'nullable|integer','note'=>'required|string|max:1000','payment_concept'=>'required|string|max:500']);
        if (!empty($data['quote_id'])) $this->assertQuoteAvailable($request);
        abort_if(preg_match('/[<>\x00-\x1F\x7F]/u', $data['payment_concept']), 422, 'El concepto contiene caracteres no permitidos.');
        $client=app(\App\Services\ClientRestrictionService::class)->scopeVisible(User::query(),$request->user())->whereKey($data['client_id'])->whereHas('roles',fn($q)=>$q->where('name','Cliente'))->firstOrFail();
        app(\App\Services\ClientRestrictionService::class)->assertDeliverable($client);
        DB::transaction(function()use($payment,$data,$request):void{
            $quote=!empty($data['quote_id'])?CrmQuote::whereKey($data['quote_id'])->lockForUpdate()->firstOrFail():null;
            $row=QuickPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($row->stripe_mode==='live' && app(\App\Services\QuickPaymentCheckout::class)->mode()==='live',409,'Los pagos de prueba no se pueden vincular a expedientes reales.');
            abort_unless($row->status==='paid',409,'Solo se vinculan pagos confirmados por Stripe.');
            if($row->matched_client_id){
                abort_unless((int)$row->matched_client_id===(int)$data['client_id'],409,'Este pago ya fue vinculado a otro representado.');
            } else {
                $row->update(['matched_client_id'=>$data['client_id'],'matched_by'=>$request->user()->id,'matched_at'=>now(),'match_note'=>$data['note']]);
            }
            app(\App\Services\Payments\QuickPaymentInvoiceService::class)->createForMatch($row->id,(int)$data['client_id'],trim($data['payment_concept']));
            if ($quote) app(\App\Services\CrmQuoteQuickPayment::class)->apply($row->fresh(),$quote,$request->user());
        });
        return back()->with('success',empty($data['quote_id'])?'Pago vinculado y comprobante creado en el COS.':'Pago vinculado al representado y al presupuesto; el saldo quedó actualizado.');
    }

    public function quote(Request $request,QuickPayment $payment)
    {
        abort_if(data_get($payment->payment_details, 'beneficiary_type') === 'group', 409, 'La conciliación de un pago compartido se realiza por beneficiario.');
        $this->assertQuoteAvailable($request);
        $data=$request->validate(['quote_id'=>'required|integer']);
        $quote=CrmQuote::findOrFail($data['quote_id']);
        if ($payment->matchedClient) app(\App\Services\ClientRestrictionService::class)->assertDeliverable($payment->matchedClient);
        app(\App\Services\CrmQuoteQuickPayment::class)->apply($payment,$quote,$request->user());
        return back()->with('success','Pago aplicado al presupuesto y saldo actualizado.');
    }

    private function assertQuoteAvailable(Request $request): void
    {
        abort_unless($request->user()->can('administrador'),403);
        abort_unless(Schema::hasTable('crm_quotes') && Schema::hasTable('crm_quote_payment_orders')
            && Schema::hasColumn('crm_quote_payment_orders','recorded_by_user_id'),503,'La actualización de presupuestos todavía no está instalada.');
    }

    public function allocation(Request $request, QuickPayment $payment, \App\Models\QuickPaymentAllocation $allocation)
    {
        abort_unless(app(\App\Services\ClientRestrictionService::class)->canReview($request->user()), 403);
        abort_unless((int) $allocation->quick_payment_id === (int) $payment->id, 404);
        $data = $request->validate(['client_id' => ['required', 'integer'], 'note' => ['required', 'string', 'max:1000']]);
        $client = app(\App\Services\ClientRestrictionService::class)->scopeVisible(User::query(), $request->user())
            ->whereKey($data['client_id'])->whereHas('roles', fn ($query) => $query->where('name', 'Cliente'))->firstOrFail();
        app(\App\Services\ClientRestrictionService::class)->assertDeliverable($client);
        app(\App\Services\Payments\QuickPaymentAllocationService::class)->match($allocation->id, $client->id, $request->user()->id, $data['note']);
        return back()->with('success', 'Asignación vinculada y comprobante registrado para el beneficiario.');
    }
}
