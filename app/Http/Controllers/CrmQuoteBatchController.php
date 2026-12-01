<?php

namespace App\Http\Controllers;

use App\Models\{CrmQuoteBatch, CrmQuoteBatchRecipient, CrmQuoteTemplate, Servicio};
use App\Services\{AppMailSettings, CrmQuoteBatchService, CrmQuoteRecipientImporter, CrmQuoteTemplates};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\{Rule, ValidationException};

class CrmQuoteBatchController extends Controller
{
    public function listing()
    {
        return view('crm.quotes.batches.index',['batches'=>CrmQuoteBatch::with('servicio')->withCount('recipients')
            ->withCount(['recipients as sent_count'=>fn ($q)=>$q->where('status','sent')])->latest()->paginate(25)]);
    }

    public function create(Request $request)
    {
        $services=Servicio::orderBy('nombre')->get(); $templates=CrmQuoteTemplate::whereNotNull('servicio_id')->get()->keyBy('servicio_id');
        $presets=$services->mapWithKeys(fn ($s)=>[$s->id=>['template_id'=>$templates->get($s->id)?->id,
            'name'=>$templates->get($s->id)?->content['service_name']??$s->nombre,'currency'=>$s->moneda ?: 'EUR',
            'content'=>$templates->get($s->id)?->content ?: app(CrmQuoteTemplates::class)->defaults($s)]]);
        $service=$request->integer('servicio_id') ?: $services->first()?->id;
        return view('crm.quotes.batches.create',['services'=>$services,'presets'=>$presets,'serviceId'=>$service,
            'content'=>$presets->get($service)['content']??[], 'contentFields'=>CrmQuoteTemplates::FIELDS,
            'sesReady'=>app(AppMailSettings::class)->sesReady()]);
    }

    public function store(Request $request,CrmQuoteRecipientImporter $importer,CrmQuoteBatchService $service)
    {
        $data=$request->validate(['uuid'=>['required','uuid'],'batch_name'=>['nullable','string','max:255'],
            'servicio_id'=>['required','integer','exists:servicios,id'],'template_id'=>['nullable','integer','exists:crm_quote_templates,id'],
            'title'=>['nullable','string','max:255'],'currency'=>['required',Rule::in(['EUR','USD','GBP'])],
            'tax_percent'=>['required','numeric','min:0','max:100'],'valid_until'=>['nullable','date','after_or_equal:today'],
            'followups_enabled'=>['required','boolean'],'content'=>['required','array'],
            'recipients'=>['nullable','file','mimes:csv,txt,xlsx','max:5120','required_without:recipient_text'],
            'recipient_text'=>['nullable','string','max:400000','required_without:recipients']]);
        if ($request->hasFile('recipients') && filled($data['recipient_text']??null)) throw ValidationException::withMessages(['recipients'=>'Use el archivo o la lista pegada, una opción a la vez.']);
        $content=app(CrmQuoteTemplates::class)->validate($data['content']);
        $content['validity_from_send']=empty($data['valid_until']) && (int)($content['validity_days']??0)>0;
        $data['title']=$data['title']??$content['headline'];
        $data['batch_name']=$data['batch_name']??($content['service_name']??$content['headline']).' · '.now('America/Caracas')->format('d/m/Y');
        $template=filled($data['template_id']??null)?CrmQuoteTemplate::findOrFail($data['template_id']):null;
        if ($template?->servicio_id && (int)$template->servicio_id!==(int)$data['servicio_id']) throw ValidationException::withMessages(['template_id'=>'La plantilla debe corresponder al servicio del lote.']);
        $subtotal=round((float)$content['unit_price'],2); $tax=round($subtotal*(float)$data['tax_percent']/100,2); $total=round($subtotal+$tax,2);
        if ($total<1 || $total>999999.99) throw ValidationException::withMessages(['content.unit_price'=>'El total por presupuesto debe estar entre 1 y 999.999,99.']);
        if (mb_strlen($content['item_description'])>255) throw ValidationException::withMessages(['content.item_description'=>'El concepto debe tener hasta 255 caracteres.']);
        $records=$importer->read($request->file('recipients'),$data['recipient_text']??null);
        $batch=DB::transaction(function () use ($data,$content,$subtotal,$tax,$total,$request,$records,$service) {
            $batch=CrmQuoteBatch::firstOrCreate(['uuid'=>$data['uuid']],['name'=>$data['batch_name'],'created_by'=>$request->user()->id,
                'servicio_id'=>$data['servicio_id'],'prototype'=>['title'=>$data['title'],'currency'=>$data['currency'],'content'=>$content,
                    'template_id'=>$data['template_id']??null,'valid_until'=>$data['valid_until']??null,
                    'followups_enabled'=>(bool)$data['followups_enabled'],'subtotal'=>$subtotal,'tax_amount'=>$tax,'total'=>$total]]);
            if ($batch->wasRecentlyCreated) $service->prepare($batch,$records);
            return $batch;
        });
        return redirect()->route('crm.quote-batches.show',$batch)->with('success','Lista importada. Revise los destinatarios antes de programar el envío por Amazon SES.');
    }

    public function show(CrmQuoteBatch $batch)
    {
        $counts=$batch->recipients()->select('status')->selectRaw('COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate','status');
        return view('crm.quotes.batches.show',['batch'=>$batch,'recipients'=>$batch->recipients()->with('quote:id,quote_number')->orderBy('row_number')->paginate(100),
            'counts'=>$counts,'selectedCount'=>$batch->recipients()->where('status','eligible')->where('selected',true)->count(),
            'statuses'=>CrmQuoteBatchRecipient::STATUSES,'sesReady'=>app(AppMailSettings::class)->sesReady()]);
    }

    public function confirm(Request $request,CrmQuoteBatch $batch,CrmQuoteBatchService $service)
    {
        $service->confirm($batch,$request->has('mode')?$this->selectionData($request):null);
        return back()->with('success','Lote programado. Los presupuestos se enviarán por Amazon SES en segundo plano.');
    }

    private function selectionData(Request $request): array
    {
        if ($request->has('selection_action')) $request->merge(['mode'=>$request->input('selection_action')]);
        return $request->validate(['mode'=>['required',Rule::in(['all','none','page'])],
            'page_ids'=>['sometimes','array','max:100'],'page_ids.*'=>['integer','distinct'],
            'recipient_ids'=>['sometimes','array','max:100'],'recipient_ids.*'=>['integer','distinct']]);
    }

    public function selection(Request $request,CrmQuoteBatch $batch,CrmQuoteBatchService $service)
    {
        $count=$service->select($batch,$this->selectionData($request));
        if ($request->expectsJson()) return response()->json(['selected_count'=>$count]);
        return back()->with('success','Selección de destinatarios guardada.');
    }

    public function preview(CrmQuoteBatch $batch)
    {
        $p=$batch->prototype;
        $snapshot=['number'=>'BORRADOR-LOTE-'.$batch->id,'title'=>$p['title'],'revision'=>1,
            'service_name'=>($p['content']['service_name']??null) ?: $batch->servicio?->nombre ?: $p['title'],'recipient'=>'Nombre del representado',
            'issued_on'=>now('America/Caracas')->format('d/m/Y'),'valid_until'=>$p['valid_until'],'description'=>null,
            'content'=>$p['content'],'currency'=>$p['currency'],'subtotal'=>$p['subtotal'],'tax_amount'=>$p['tax_amount'],'total'=>$p['total'],
            'items'=>[['description'=>$p['content']['item_description'],'quantity'=>1,'unit_price'=>$p['subtotal'],'amount'=>$p['subtotal']]]];
        return response()->view('crm.quotes.document',['snapshot'=>$snapshot,'payUrl'=>null,'pdf'=>false])->header('Cache-Control','private, no-store');
    }

    public function cancel(CrmQuoteBatch $batch,CrmQuoteBatchService $service)
    {
        $service->cancel($batch);
        return back()->with('success','Se cancelaron los envíos pendientes de este lote.');
    }

    public function sample()
    {
        return response("nombre,email\r\nNombre Apellido,representado@example.com\r\n",200,['Content-Type'=>'text/csv; charset=UTF-8',
            'Content-Disposition'=>'attachment; filename="Lista-presupuestos.csv"']);
    }
}
