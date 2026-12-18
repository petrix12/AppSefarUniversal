<?php
namespace App\Http\Controllers;
use App\Models\{CommunicationThread,CommunicationMessage,CommunicationMailAccount,User,Lead,CrmQuote};
use App\Services\{CommunicationAccess,CommunicationService,CommunicationAiDraft};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommunicationController extends Controller
{
    public function __construct(private CommunicationAccess $access,private CommunicationService $communications) {}
    private function contact(Request $request,string $kind,int $id)
    {
        if ($kind==='client') {
            $q=User::whereKey($id)->whereHas('roles',fn ($r)=>$r->where('name','Cliente'));
            if (!$this->access->administrator($request->user())) $q->where('owner_id',$request->user()->id);
        } else {
            $q=Lead::whereKey($id);
            if (!$this->access->administrator($request->user())) $q->where('user_id',$request->user()->id);
        }
        return $q->firstOrFail();
    }
    public function contacts(Request $request)
    {
        $q=$request->validate(['q'=>'required|string|min:2|max:100'])['q']; $term='%'.addcslashes($q,'%_\\').'%';
        $users=User::whereHas('roles',fn ($r)=>$r->where('name','Cliente'))->where(fn ($u)=>$u->where('name','like',$term)->orWhere('email','like',$term));
        $leads=Lead::where(fn ($u)=>$u->where('nombre','like',$term)->orWhere('email','like',$term));
        if (!$this->access->administrator($request->user())) { $users->where('owner_id',$request->user()->id); $leads->where('user_id',$request->user()->id); }
        $data=$users->limit(10)->get(['id','name','email'])->map(fn ($u)=>['id'=>$u->id,'kind'=>'client','name'=>$u->name,'email'=>$u->email])
            ->concat($leads->limit(10)->get(['id','nombre','email'])->map(fn ($u)=>['id'=>$u->id,'kind'=>'lead','name'=>$u->nombre,'email'=>$u->email]));
        return response()->json(['data'=>$data->values()])->header('Cache-Control','private, no-store');
    }
    public function inbox(Request $request)
    {
        abort_unless($this->communications->ready(),503,'Aplica la migración de comunicaciones para abrir la bandeja.');
        $data=$request->validate(['thread'=>'nullable|integer|min:1','client'=>'nullable|integer|min:1','lead'=>'nullable|integer|min:1',
            'q'=>'nullable|string|max:100','channel'=>'nullable|in:email,whatsapp,instagram,facebook,telegram','account'=>'nullable|string|regex:/^[a-f0-9]{64}$/D',
            'folder'=>['nullable',\Illuminate\Validation\Rule::in(array_keys(\App\Services\CommunicationInbox::FOLDERS))],
            'from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d','quote'=>'nullable|integer|min:1','nuevo'=>'nullable|boolean']);
        if (!empty($data['from']) && !empty($data['to']) && $data['to']<$data['from']) throw ValidationException::withMessages(['to'=>'La fecha final debe ser igual o posterior a la inicial.']);
        $channelAccounts=app(\App\Services\CommunicationChannelAccounts::class)->forUser($request->user());
        $query=$this->access->scope(CommunicationThread::query(),$request->user());
        if (!empty($data['account'])) {
            $channelAccount=$channelAccounts->get($data['account']);
            abort_unless($channelAccount,404);
            $query->where('workspace_id',$channelAccount['workspace_id'])->where('connection_id',$channelAccount['connection_id'])->where('channel',$channelAccount['channel']);
        }
        if (!empty($data['q'])) $query->where(fn ($q)=>$q->where('contact_name','like','%'.addcslashes($data['q'],'%_\\').'%')->orWhere('contact_email','like','%'.addcslashes($data['q'],'%_\\').'%'));
        if (!empty($data['channel'])) $query->where('channel',$data['channel']);
        if (!empty($data['quote'])) $query->whereHas('messages',fn ($m)=>$m->where('quote_id',$data['quote']));
        if (!empty($data['from'])) $query->where('last_message_at','>=',\Carbon\Carbon::parse($data['from'],'America/Caracas')->startOfDay()->setTimezone(config('app.timezone')));
        if (!empty($data['to'])) $query->where('last_message_at','<=',\Carbon\Carbon::parse($data['to'],'America/Caracas')->endOfDay()->setTimezone(config('app.timezone')));
        $folder=$data['folder']??'all';
        $inbox=app(\App\Services\CommunicationInbox::class);
        $inbox->filter($query,$folder);
        if ($folder==='replies') $query->with('latestQuoteReply.quote:id,quote_number');
        $threads=$query->with('client:id,name,email,owner_id','lead:id,nombre,email,user_id','latestMessage')->withCount(['messages as pending_count'=>fn ($m)=>$m->where('direction','in')->whereNull('handled_at')->where('status','!=','deleted')->where(fn ($m)=>$m->whereNull('classification')->orWhere('classification','!=','automatic'))])
            ->orderByDesc('last_message_at')->paginate(25, ['*'], 'threads_page')->withQueryString();
        $selected=!empty($data['thread'])?$this->access->scope(CommunicationThread::whereKey($data['thread']),$request->user())->with('client','lead')->firstOrFail():null;
        if ($selected && !empty($data['account']) && ($selected->workspace_id!==$channelAccount['workspace_id'] || $selected->connection_id!==$channelAccount['connection_id'] || $selected->channel!==$channelAccount['channel'])) abort(422,'La conversación pertenece a otra cuenta.');
        if ($selected && ((!empty($data['client']) && (int)$selected->client_id!==(int)$data['client']) || (!empty($data['lead']) && (int)$selected->lead_id!==(int)$data['lead']))) abort(422,'La conversación pertenece a otro contacto.');
        $client=!empty($data['client'])?$this->contact($request,'client',(int)$data['client']):$selected?->client;
        $lead=!empty($data['lead'])?$this->contact($request,'lead',(int)$data['lead']):$selected?->lead;
        if (!$selected && !$client && !$lead && empty($data['nuevo'])) $selected=$threads->first();
        $client??=$selected?->client; $lead??=$selected?->lead;
        $messages=$selected?$selected->messages()->with('quote:id,quote_number','senderAccount:id,email,display_name','mailLog')->latest('id')->paginate(50,['*'],'messages_page')->withQueryString():null;
        if ($messages && Schema::hasTable('crm_followups')) $messages->getCollection()->load('internalFollowup','quoteInternalFollowup');
        if ($selected && !empty($data['thread']) && $messages) $inbox->read($messages->getCollection(),$request->user());
        $channels=($client || $lead)?$this->access->scope(CommunicationThread::query(),$request->user())
            ->when($client,fn ($t)=>$t->where('client_id',$client->id),fn ($t)=>$t->where('lead_id',$lead?->id))->latest('last_message_at')->get()->groupBy('channel'):collect();
        $hasUnsubscribe=$selected ? ($selected->messages()->where('direction','in')->where('status','!=','deleted')->where('classification','unsubscribe')->exists()
            || app(\App\Services\CrmQuoteEmailPreferences::class)->blocked($selected->contact_email ?: '')) : false;
        return response()->view('communications.index',compact('threads','selected','messages','client','lead','channels','folder','channelAccounts','hasUnsubscribe')+[
            'inboxCounts'=>$inbox->counts($request->user()),
            'mailAccount'=>CommunicationMailAccount::where('user_id',$request->user()->id)->first(),'requestId'=>(string)Str::uuid(),'isAdministrator'=>$this->access->administrator($request->user()),
        ])->header('Cache-Control','private, no-store');
    }
    public function draftAi(Request $request, CommunicationThread $thread, CommunicationAiDraft $draft)
    {
        $this->access->thread($request->user(),$thread);
        abort_unless($thread->channel==='email' && blank($thread->external_source),422,'Esta conversación se responde desde su canal de origen.');
        $data=$request->validate(['message_id'=>'required|integer|min:1','instructions'=>'nullable|string|max:1000']);
        try {
            $result=$draft->generate($thread,(int)$data['message_id'],$data['instructions']??null);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            \Log::warning('No se pudo generar un borrador de comunicación.',[
                'thread_id'=>$thread->id,'message_id'=>(int)$data['message_id'],'error_type'=>get_class($exception),
            ]);
            return response()->json(['message'=>'No se pudo generar el borrador. Revisa la configuración de IA o inténtalo de nuevo.'],503)
                ->header('Cache-Control','private, no-store');
        }
        return response()->json($result)->header('Cache-Control','private, no-store');
    }
    public function send(Request $request)
    {
        $data=$request->validate(['request_id'=>'required|uuid','thread_id'=>'nullable|integer|min:1','client_id'=>'nullable|integer|min:1','lead_id'=>'nullable|integer|min:1',
            'subject'=>'nullable|string|max:180','body'=>'required|string|max:12000','reply_to_message_id'=>'nullable|integer|min:1','sender'=>'nullable|in:personal,app']);
        $sender=$data['sender']??'personal';
        if ($sender==='app') abort_unless($this->access->administrator($request->user()),403);
        if (!empty($data['thread_id'])) { $thread=CommunicationThread::findOrFail($data['thread_id']); $this->access->thread($request->user(),$thread); }
        else {
            abort_unless((!empty($data['client_id']))!==(!empty($data['lead_id'])),422,'Seleccione un representado o solicitante.');
            $contact=$this->contact($request,!empty($data['client_id'])?'client':'lead',(int)($data['client_id']??$data['lead_id']));
            $thread=$this->communications->emailThread($contact instanceof User?$contact:null,$contact instanceof Lead?$contact:null);
        }
        abort_if(filled($thread->external_source),422,'Este historial se importa desde una plataforma externa. Responde desde su plataforma de origen.');
        if ($thread->whatsapp_qr_account_id) abort_unless(app(\App\Services\WhatsappQrGateway::class)->ready() && \App\Models\WhatsappQrAccount::whereKey($thread->whatsapp_qr_account_id)->where('enabled',true)->exists(),422,'Este número QR está pausado o todavía no está habilitado.');
        $account=null;
        abort_if($sender==='app' && $thread->channel!=='email',422,'El buzón compartido solo envía correos.');
        if ($thread->channel==='email') {
            $account=app(\App\Services\SharedCommunicationMail::class)->accountFor($request->user(),$sender);
            $recipient=$thread->client?->email ?: $thread->lead?->email ?: $thread->contact_email;
            if (!filter_var($recipient,FILTER_VALIDATE_EMAIL)) throw ValidationException::withMessages(['body'=>'Este contacto necesita un correo válido.']);
            if ($thread->contact_email!==$recipient) $thread->update(['contact_email'=>$recipient]);
            if (blank($data['subject']??'')) throw ValidationException::withMessages(['subject'=>'Escribe el asunto del correo.']);
        }
        $parent=!empty($data['reply_to_message_id'])?$thread->messages()->whereKey($data['reply_to_message_id'])->where('direction','in')->firstOrFail():$thread->latestIncoming()->whereNull('handled_at')->first();
        $body=trim(\App\Support\RepresentedLanguage::label($data['body']));
        if ($body==='') throw ValidationException::withMessages(['body'=>'Escribe el mensaje.']);
        if ($thread->channel!=='email' && mb_strlen($body)>4000) throw ValidationException::withMessages(['body'=>'Los mensajes de este canal admiten hasta 4.000 caracteres.']);
        $message=$this->communications->enqueue($thread,['created_by'=>$request->user()->id,'subject'=>$data['subject']??null,'body'=>$body,
            'sender_account_id'=>$account?->id,'reply_to_message_id'=>$parent?->id,'quote_id'=>$parent?->quote_id,
            'headers'=>['in_reply_to'=>$parent?->provider_message_id,'sender'=>$sender]],'manual:'.$request->user()->id.':'.$data['request_id']);
        abort_unless((int)$message->created_by===(int)$request->user()->id && (int)$message->thread_id===(int)$thread->id && $message->body===$body && $message->subject===($data['subject']??null)
            && (int)$message->sender_account_id===(int)$account?->id && data_get($message->headers,'sender','personal')===$sender,409,'El envío ya fue utilizado para otro mensaje.');
        \App\Jobs\SendCommunication::dispatchAfterResponse($message->id);
        return redirect()->route('communications.index',['thread'=>$thread->id])->with('success','Mensaje en cola. Su estado se actualizará al confirmarlo el proveedor.');
    }
    public function handled(Request $request,CommunicationMessage $message)
    {
        $this->access->thread($request->user(),$message->thread);
        abort_unless($message->direction==='in',422);
        $fields=['handled_at'=>now(),'handled_by'=>$request->user()->id];
        if (app(\App\Services\CommunicationInbox::class)->ready()) $fields+=['read_at'=>$message->read_at ?: now(),'read_by'=>$message->read_by ?: $request->user()->id,'attention_required'=>false];
        $message->forceFill($fields)->save();
        return back()->with('success','Respuesta marcada como atendida.');
    }
    public function attention(Request $request, CommunicationMessage $message)
    {
        $this->access->thread($request->user(),$message->thread);
        abort_unless($message->direction==='in' && app(\App\Services\CommunicationInbox::class)->ready(),422);
        $message->forceFill(['attention_required'=>true,'handled_at'=>null,'handled_by'=>null])->save();
        return back()->with('success','Comunicación marcada para atención del equipo.');
    }
    public function associate(Request $request,CommunicationThread $thread)
    {
        abort_unless($this->access->administrator($request->user()),403);
        $data=$request->validate(['contact_kind'=>'required|in:client,lead','contact_id'=>'required|integer|min:1']);
        $contact=$this->contact($request,$data['contact_kind'],(int)$data['contact_id']);
        $thread->update(['client_id'=>$contact instanceof User?$contact->id:null,'lead_id'=>$contact instanceof Lead?$contact->id:null]);
        return back()->with('success','Conversación vinculada al representado.');
    }
}
