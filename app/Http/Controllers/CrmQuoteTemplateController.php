<?php
namespace App\Http\Controllers;
use App\Models\{CrmQuoteTemplate, Servicio};
use App\Services\CrmQuoteTemplates;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
class CrmQuoteTemplateController extends Controller
{
    public function listing() { return view('crm.quotes.templates.index',['templates'=>CrmQuoteTemplate::with('servicio')->orderBy('name')->get()]); }
    public function create(Request $request)
    {
        $service=Servicio::find($request->integer('servicio_id')) ?: Servicio::orderBy('nombre')->firstOrFail();
        return $this->form(new CrmQuoteTemplate(['name'=>'Presupuesto · '.$service->nombre,'servicio_id'=>$service->id,'content'=>app(CrmQuoteTemplates::class)->defaults($service)]));
    }
    public function edit(CrmQuoteTemplate $template) { return $this->form($template); }
    private function form(CrmQuoteTemplate $template)
    {
        $services=Servicio::orderBy('nombre')->get();
        return view('crm.quotes.templates.form',['template'=>$template,'services'=>$services,'contentFields'=>CrmQuoteTemplates::FIELDS,
            'serviceDefaults'=>$services->mapWithKeys(fn ($s)=>[$s->id=>app(CrmQuoteTemplates::class)->defaults($s)])]);
    }
    public function store(Request $request) { return $this->save($request,new CrmQuoteTemplate); }
    public function update(Request $request, CrmQuoteTemplate $template) { return $this->save($request,$template); }
    private function save(Request $request, CrmQuoteTemplate $template)
    {
        $data=$request->validate(['name'=>['required','string','max:255'],'servicio_id'=>['required','integer','exists:servicios,id',
            Rule::unique('crm_quote_templates','servicio_id')->ignore($template->id)],'content'=>['required','array']]);
        $data['content']=app(CrmQuoteTemplates::class)->validate($data['content']);
        $template->fill($data); $template->slug ??= 'servicio-'.Str::uuid();
        $template->revision=$template->exists?$template->revision+1:1; $template->updated_by=$request->user()->id; $template->save();
        return redirect()->route('crm.quote-templates.edit',$template)->with('success','Plantilla guardada. Los presupuestos existentes conservan su contenido.');
    }
}
