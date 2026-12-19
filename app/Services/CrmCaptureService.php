<?php
namespace App\Services;
use App\Models\{CrmCaptureAsset,CrmCaptureEvent,User,Lead};
use Illuminate\Support\Facades\{DB,Schema,Validator};

class CrmCaptureService
{
    public const TYPES=['text'=>'Texto corto','textarea'=>'Texto largo','email'=>'Correo','tel'=>'Teléfono','number'=>'Número','date'=>'Fecha','select'=>'Selección','checkbox'=>'Casilla'];
    public function submit(CrmCaptureAsset $asset,array $input, ?\App\Support\CrmCaptureRecipient $recipient=null): CrmCaptureEvent
    {
        abort_unless($asset->is_active,404);
        app(PublicRegistrationGuard::class)->validate(array_intersect_key($input, array_flip(['website', 'registration_website'])));
        $base=Validator::make($input,['request_id'=>'required|uuid','website'=>'nullable|size:0','answers'=>'sometimes|array'])->validate();
        $rules=[];
        foreach ($asset->type==='form'?($asset->fields??[]):[] as $field) {
            $r=[$field['required']?'required':'nullable'];
            $r[]=match($field['type']){'email'=>'email:rfc','number'=>'numeric','date'=>'date_format:Y-m-d','checkbox'=>'accepted',default=>'string'};
            if ($field['type']==='select') $r[]=\Illuminate\Validation\Rule::in($field['options']??[]);
            if (!in_array($field['type'],['checkbox','number'],true)) $r[]='max:'.($field['type']==='textarea'?3000:300);
            $rules[$field['key']]=$r;
        }
        $values=Validator::make($input['answers']??[],$rules)->validate();
        app(PublicRegistrationGuard::class)->validate($values, PublicRegistrationGuard::NAME_FIELDS, 'email', 'answers.', checkHoneypot: false);
        $hash=hash('sha256',json_encode($recipient ? ['answers'=>$values,'recipient'=>$recipient->identity()] : $values,JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($asset,$base,$values,$hash,$recipient) {
            CrmCaptureAsset::whereKey($asset->id)->lockForUpdate()->firstOrFail();
            $existing=$asset->events()->where('request_id',$base['request_id'])->first();
            if ($existing) { abort_unless(hash_equals($existing->payload_hash,$hash),409,'La respuesta ya se registró con otro contenido.');return $existing; }
            $client=$recipient?->client;$lead=$recipient?->lead;
            if ($asset->type==='form' && !$client && !$lead) {
                // A personal email link pins the CRM identity even if the answer contains a corrected address.
                $email=mb_strtolower(trim($recipient?->defaults['email'] ?? $values['email']));
                DB::table('crm_capture_contacts')->insertOrIgnore(['email'=>$email,'created_at'=>now(),'updated_at'=>now()]);
                DB::table('crm_capture_contacts')->where('email',$email)->lockForUpdate()->first();
                $clients=User::role('Cliente')->whereRaw('LOWER(TRIM(email)) = ?',[$email])->limit(2)->get();
                $leads=Lead::whereRaw('LOWER(TRIM(email)) = ?',[$email])->limit(2)->get();
                if ($clients->count()>1 || ($clients->isEmpty() && $leads->count()>1)) {
                    // Keep the response for review rather than guessing an identity.
                } elseif ($clients->count()===1) $client=$clients->first();
                elseif ($leads->count()===1) $lead=$leads->first();
                else $lead=Lead::create(['nombre'=>$values['name']??$email,'email'=>$email,'telefono'=>$values['phone']??null,
                    'origen'=>'Formulario: '.$asset->name,'estado'=>Lead::STATUS_OPEN,'etapa'=>Lead::STAGE_NEW,'user_id'=>$asset->owner_id]);
                DB::table('crm_capture_contacts')->where('email',$email)->update(['client_id'=>$client?->id,'lead_id'=>$lead?->id,'updated_at'=>now()]);
            }
            $event=$asset->events()->create(['request_id'=>$base['request_id'],'kind'=>$asset->type==='form'?'crm.form_submitted':'crm.cta_clicked',
                'payload_hash'=>$hash,'client_id'=>$client?->id,'lead_id'=>$lead?->id,'data'=>$values,'field_snapshot'=>$asset->fields??[]]);
            if ($asset->type==='form' && ($client || $lead) && Schema::hasTable('crm_activities')) {
                \App\Models\CrmActivity::create(['client_id'=>$client?->id,'lead_id'=>$lead?->id,'type'=>'other','subject'=>'Formulario recibido: '.$asset->name,
                    'details'=>'Respuesta #'.$event->id.' disponible en los formularios recibidos de la ficha del contacto.','occurred_at'=>now()]);
            }
            app(CrmCaptureOwnerNotifications::class)->prepare($event);
            DB::afterCommit(fn ()=>$this->dispatch($event));
            return $event;
        });
    }
    public function dispatch(CrmCaptureEvent $event): void
    {
        if ($event->dispatched_at || !Schema::hasTable('automation_rules')) return;
        try {
            $asset=$event->asset;
            // Ambiguous contact responses stay available for manual review.
            if ($event->kind==='crm.form_submitted' && !$event->client_id && !$event->lead_id) { $event->update(['error_code'=>'ambiguous_contact']);return; }
            app(AutomationEngine::class)->trigger($event->kind,$event->client,[
                'capture'=>['id'=>$asset->id,'name'=>$asset->name,'type'=>$asset->type,'owner_id'=>$event->client?->owner_id ?: $event->lead?->user_id ?: $asset->owner_id,
                    'submission_id'=>$event->id,'lead_id'=>$event->lead_id,'data'=>$event->data],
            ],'capture:'.$event->id,$event->created_at);
            $event->update(['dispatched_at'=>now(),'error_code'=>null]);
        } catch (\Throwable $e) {
            $event->update(['error_code'=>'dispatch_pending']);
            \Log::warning('Evento de captación pendiente de automatizar.',['event_id'=>$event->id,'error_type'=>get_class($e)]);
        }
    }
}
