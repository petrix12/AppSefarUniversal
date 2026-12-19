<?php
namespace App\Http\Controllers;
use App\Models\{CrmCaptureAsset,User};
use App\Services\{CrmCaptureService,CrmCaptureLinks,RegistrationCaptcha,RegistrationSecurity};
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\{Rule,ValidationException};

class CrmCaptureController extends Controller
{
    private function admin(Request $request): void { abort_unless($request->user()?->hasRole('Administrador') && !$request->user()->hasRole('Cliente'),403); }
    public function emailOptions(Request $request,\App\Services\EmailCaptureBlocks $blocks)
    {
        abort_unless($request->user() && !$request->user()->hasRole('Cliente'),403);
        $data=$request->validate(['q'=>'nullable|string|max:100','type'=>'nullable|in:form,cta']);
        if (!\Schema::hasTable('crm_capture_assets')) return response()->json(['data'=>[]])->header('Cache-Control','private, no-store');
        $assets=$blocks->published()->when($data['type']??null,fn ($q,$type)=>$q->where('type',$type))
            ->when($data['q']??null,fn ($q,$term)=>$q->where(fn ($q)=>$q->where('name','like','%'.addcslashes($term,'%_\\').'%')->orWhere('title','like','%'.addcslashes($term,'%_\\').'%')))
            ->orderBy('name')->limit(50)->get();
        return response()->json(['data'=>$assets->map(fn ($asset)=>['slug'=>$asset->slug,'type'=>$asset->type,'name'=>$asset->name,
            'title'=>$asset->title,'body'=>$asset->body,'button'=>$asset->button,'url'=>route('crm.capture.public',$asset->slug),
            'token'=>$blocks->token($asset->slug),'html'=>'<div data-sefar-capture="'.$asset->slug.'">'.$blocks->card($asset).'</div>'])->values()])->header('Cache-Control','private, no-store');
    }
    public function listing(Request $request) { $this->admin($request);return view('crm.capture.index',['assets'=>CrmCaptureAsset::withCount('events')->latest()->paginate(20)]); }
    public function create(Request $request) { $this->admin($request);$type=$request->validate(['type'=>'required|in:form,cta'])['type'];return $this->editor(new CrmCaptureAsset(['type'=>$type,'title'=>$type==='form'?'Conversemos sobre tu próximo paso':'Da el siguiente paso','button'=>$type==='form'?'Enviar solicitud':'Quiero saber más','fields'=>[['key'=>'name','type'=>'text','label'=>'Nombre','required'=>true],['key'=>'email','type'=>'email','label'=>'Correo','required'=>true],['key'=>'phone','type'=>'tel','label'=>'Teléfono','required'=>false]]])); }
    public function edit(Request $request,CrmCaptureAsset $asset) { $this->admin($request);return $this->editor($asset); }
    private function editor(CrmCaptureAsset $asset) { return view('crm.capture.edit',['asset'=>$asset,'fieldTypes'=>CrmCaptureService::TYPES,
        'turnstileEnabled'=>app(RegistrationCaptcha::class)->settings()['enabled'],
        'staff'=>User::whereDoesntHave('roles',fn ($q)=>$q->where('name','Cliente'))->orderBy('name')->get(['id','name']),
        'forms'=>CrmCaptureAsset::where('type','form')->get(['id','name'])]); }
    public function save(Request $request,?CrmCaptureAsset $asset=null)
    {
        $this->admin($request);$data=$request->validate(['type'=>'required|in:form,cta','name'=>'required|string|max:200','title'=>'required|string|max:200',
            'body'=>'nullable|string|max:3000','button'=>'required|string|max:80','thank_you'=>'nullable|string|max:1000','fields_json'=>'nullable|json',
            'target_url'=>'nullable|url:https|max:2000','form_id'=>'nullable|integer','owner_id'=>'nullable|integer','is_active'=>'nullable|boolean']);
        if ($asset?->exists && $asset->type!==$data['type']) abort(422);
        $fields=json_decode($data['fields_json']??'[]',true);
        if ($data['type']==='form') {
            $validated=\Validator::make(['fields'=>$fields],['fields'=>'required|array|min:1|max:25','fields.*'=>'array:key,type,label,required,options',
                'fields.*.key'=>'required|string|regex:/^[a-z][a-z0-9_]{0,39}$/D|distinct','fields.*.label'=>'required|string|max:150',
                'fields.*.type'=>['required',Rule::in(array_keys(CrmCaptureService::TYPES))],'fields.*.required'=>'required|boolean',
                'fields.*.options'=>'nullable|array|max:30','fields.*.options.*'=>'required|string|max:200'])->validate();
            $fields=$validated['fields'];$email=collect($fields)->firstWhere('key','email');
            if (!$email || $email['type']!=='email' || !$email['required']) throw ValidationException::withMessages(['fields_json'=>'Incluye un campo email de tipo correo y obligatorio para vincular la respuesta al CRM.']);
            foreach ($fields as $field) if ($field['type']==='select' && empty($field['options'])) throw ValidationException::withMessages(['fields_json'=>'Añade opciones al campo de selección.']);
        }
        if (!empty($data['owner_id'])) User::whereKey($data['owner_id'])->whereDoesntHave('roles',fn ($q)=>$q->where('name','Cliente'))->firstOrFail();
        if (!empty($data['form_id'])) CrmCaptureAsset::whereKey($data['form_id'])->where('type','form')->firstOrFail();
        if ($data['type']==='cta' && empty($data['target_url']) && empty($data['form_id'])) throw ValidationException::withMessages(['target_url'=>'Selecciona un formulario o una URL de destino.']);
        unset($data['fields_json']);$data['fields']=$data['type']==='form'?$fields:[];$data['is_active']=$request->boolean('is_active');$data['updated_by']=$request->user()->id;
        $asset??=new CrmCaptureAsset(['slug'=>(string)Str::uuid()]);$asset->fill($data)->save();
        return redirect()->route('crm.capture.edit',$asset)->with('success','Diseño guardado.');
    }
    public function responses(Request $request,CrmCaptureAsset $asset) { $this->admin($request);return view('crm.capture.responses',['asset'=>$asset,'events'=>$asset->events()->with('client:id,name','lead:id,nombre')->latest()->paginate(25)]); }
    public function clientResponses(Request $request,User $user) {
        abort_unless(app(\App\Services\CommunicationAccess::class)->client($request->user(),$user),403);
        app(\App\Services\ClientRestrictionService::class)->assertReadable($user,$request->user());
        $data=$request->validate(['response'=>'nullable|integer|min:1']);$selectedResponse=$data['response']??null;
        if (\Schema::hasTable('crm_capture_events')) {
            $query=\App\Models\CrmCaptureEvent::where('client_id',$user->id)->where('kind','crm.form_submitted')->with('asset:id,name,title')->latest('id');
            if ($selectedResponse) {
                $event=$query->whereKey($selectedResponse)->firstOrFail();
                $events=new \Illuminate\Pagination\LengthAwarePaginator([$event],1,15);
            } else $events=$query->paginate(15);
        } else {
            abort_if($selectedResponse,404);$events=new \Illuminate\Pagination\LengthAwarePaginator([],0,15);
        }
        return response()->view('crm.capture.client-responses',compact('user','events','selectedResponse'))->header('Cache-Control','private, no-store');
    }
    public function show(Request $request,string $slug,CrmCaptureLinks $links) {
        $asset=CrmCaptureAsset::where('slug',$slug)->where('is_active',true)->firstOrFail();
        $recipient=$links->resolve($asset,$request->query('recipient_token'));
        return response()->view('crm.capture.public',['asset'=>$asset,'prefilledAnswers'=>$links->answers($asset,$recipient),'recipientToken'=>$request->query('recipient_token')])
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer')->header('X-Robots-Tag','noindex, nofollow');
    }
    public function submit(Request $request,string $slug,CrmCaptureService $service) {
        $asset=CrmCaptureAsset::where('slug',$slug)->where('is_active',true)->firstOrFail();
        $links=app(CrmCaptureLinks::class);$recipient=$links->resolve($asset,$request->query('recipient_token'));
        $this->securityOutcome($request,'submitted',$asset);
        try {
            $captcha=app(RegistrationCaptcha::class);$settings=$captcha->settings();
            $action=$asset->type==='form'?'form_submit':'cta_submit';
            if (!$settings['enabled']) $captcha->track($request,$action,'disabled');
            if ($settings['enabled']) {
                try {
                    $available=$captcha->ready($settings);
                    if (!$available) $captcha->track($request,$action,'not_ready');
                    $valid=$available && $captcha->verify($request,$action,$settings);
                } catch (\Throwable) { $available=false;$valid=false; }
                if (!$available) {
                    $this->securityOutcome($request,'captcha_unavailable',$asset);
                    return $this->submissionError($request,$asset,$links,$recipient,['captcha'=>['La verificación de seguridad no está disponible temporalmente. Intenta más tarde.']],503);
                }
                if (!$valid) {
                    $this->securityOutcome($request,'captcha_rejected',$asset);
                    throw ValidationException::withMessages(['captcha'=>'Completa de nuevo la verificación de seguridad.']);
                }
            }
            $event=$service->submit($asset,$request->all(),$recipient);
        }
        catch (ValidationException $e) {
            if ($request->expectsJson()) throw $e;
            return $this->submissionError($request,$asset,$links,$recipient,$e->errors(),422);
        }
        $this->securityOutcome($request,$asset->type==='form'?'form_submitted':'cta_executed',$asset,$event->client_id);
        if ($request->expectsJson()) return response()->json(['ok'=>true]);
        if ($asset->type==='cta') {
            $form=$asset->form_id?$asset->form()->where('is_active',true)->where('type','form')->firstOrFail():null;
            $target=$form?($recipient?$recipient->url($form):route('crm.capture.public',$form->slug)):$asset->target_url;
            return redirect()->away($target);
        }
        return redirect()->route('crm.capture.public',['slug'=>$asset->slug,'success'=>1]);
    }
    private function submissionError(Request $request,CrmCaptureAsset $asset,CrmCaptureLinks $links,?\App\Support\CrmCaptureRecipient $recipient,array $errors,int $status)
    {
        $headers=['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow'];
        if ($status===503) $headers['Retry-After']='60';
        if ($request->expectsJson()) return response()->json(['message'=>reset($errors)[0],'errors'=>$errors],$status,$headers);
        return response()->view('crm.capture.public',['asset'=>$asset,'validationErrors'=>$errors,'submittedAnswers'=>$request->input('answers',[]),
            'prefilledAnswers'=>$links->answers($asset,$recipient),'recipientToken'=>$request->query('recipient_token')],$status,$headers);
    }
    private function securityOutcome(Request $request,string $outcome,CrmCaptureAsset $asset,?int $clientId=null): void
    {
        $context=$request->attributes->get(RegistrationSecurity::CONTEXT);
        if (!is_array($context)) return;
        $context['service']=mb_substr(($asset->type==='form'?'Formulario: ':'CTA: ').$asset->name,0,200);
        $context['outcome']=$outcome;$context['user_id']=$clientId;
        $request->attributes->set(RegistrationSecurity::CONTEXT,$context);
    }
}
