<?php

namespace App\Services;

use App\Jobs\ProcessCrmFollowup;
use App\Mail\CrmFollowupMail;
use App\Models\{CommunicationMessage,CrmCaptureEvent,CrmFollowup,CrmFollowupRecipient,CrmQuoteDelivery,Task,User};
use App\Notifications\ClientAppNotification;
use Illuminate\Support\Facades\{DB,Log,Mail,Notification,Schema};
use Illuminate\Support\Str;

class CrmFollowupService
{
    public function ready(): bool { return Schema::hasTable('crm_followups') && Schema::hasTable('crm_followup_recipients'); }

    public function email(CommunicationMessage $message): void
    {
        if ($message->direction!=='in' || $message->status==='deleted' || $message->classification==='automatic' || $message->thread->channel!=='email' || filled($message->thread->external_source)) return;
        $thread=$message->thread;
        $this->prepare('email',$message->id,$thread->client_id,$thread->lead_id,'Correo recibido',Str::limit($message->subject ?: 'Nueva comunicación del representado',180));
    }

    public function form(CrmCaptureEvent $event): void
    {
        if ($event->kind!=='crm.form_submitted') return;
        $this->prepare('form',$event->id,$event->client_id,$event->lead_id,'Formulario recibido',$event->asset?->name ?: 'Nueva respuesta de formulario');
    }

    public function quote(CrmQuoteDelivery $delivery): void
    {
        if ($delivery->kind!=='initial' || $delivery->status!=='sent') return;
        $quote=$delivery->quote;if (!$quote) return;
        $this->prepare('quote',$delivery->id,$quote->client_id,$quote->lead_id,'Presupuesto enviado',($delivery->snapshot['number']??'').' · '.($delivery->snapshot['service_name']??$quote->title));
    }

    private function prepare(string $type,int $sourceId,?int $clientId,?int $leadId,string $title,string $description): void
    {
        if (!$this->ready() || (!$clientId && !$leadId) || !in_array($type,app(CrmFollowupPolicy::class)->get()['events'],true)) return;
        $row=CrmFollowup::firstOrCreate(['source_type'=>$type,'source_id'=>$sourceId],[
            'client_id'=>$clientId,'lead_id'=>$leadId,'context'=>['title'=>$title,'description'=>$description],
        ]);
        if ($row->wasRecentlyCreated) DB::afterCommit(fn()=>ProcessCrmFollowup::dispatchAfterResponse($row->id));
    }

    public function source(CrmFollowup $followup)
    {
        return match($followup->source_type) {'email'=>CommunicationMessage::find($followup->source_id),'form'=>CrmCaptureEvent::find($followup->source_id),'quote'=>CrmQuoteDelivery::find($followup->source_id),default=>null};
    }

    public function currentOwner(CrmFollowup $followup): ?User
    {
        $id=$followup->client?->owner_id ?: $followup->lead?->user_id;
        $owner=$id?User::find($id):null;
        return $owner && $owner->roles()->exists() && !$owner->hasRole('Cliente')?$owner:null;
    }

    public function canView(User $actor,CrmFollowup $followup): bool
    {
        if ($actor->hasRole('Cliente')) return false;
        if (app(CommunicationAccess::class)->administrator($actor)) return true;
        if (!$this->readableSource($followup)) return false;
        return $this->currentOwner($followup)?->id===$actor->id
            || (app(CrmFollowupPolicy::class)->interested($actor) && $followup->recipients()->where('user_id',$actor->id)->exists());
    }

    public function process(int $id): void
    {
        try {
            $followup=DB::transaction(function () use ($id) {
                $row=CrmFollowup::whereKey($id)->lockForUpdate()->first();
                if (!$row) return null;
                $source=$this->source($row);
                if (!$this->consistent($row,$source) || (!$row->client && !$row->lead) || ($row->source_type==='email' && ($source->status==='deleted' || $source->classification==='automatic'))) {
                    $row->update(['prepared_at'=>now(),'error_code'=>'source_unavailable']);
                    $row->recipients()->whereIn('email_status',['pending','disabled'])->update(['email_status'=>'cancelled','error_code'=>'source_unavailable']);return $row;
                }
                if ($row->prepared_at) return $row;
                $policy=app(CrmFollowupPolicy::class);$settings=$policy->get();$owner=$this->currentOwner($row);
                $context=$row->context+['contact_name'=>$row->client?->name ?: $row->lead?->nombre ?: 'Representado'];
                $row->owner_id=$owner?->id;
                if ($owner && Schema::hasTable('tasks')) {
                    $attributes=['user_id'=>$owner->id,'contact_id'=>$row->client_id,'title'=>Str::limit($context['title'].': '.$context['contact_name'],240,''),
                        'description'=>$context['description']."\n\n".'Revisar y dar seguimiento: '.$this->url($row)."\n".'[crm_followup:'.$row->id.']',
                        'due_date'=>now('America/Caracas')->addDays((int)$settings['due_days'])->toDateString(),'status'=>Task::STATUS_PENDING];
                    if (Schema::hasColumn('tasks','skip_hubspot_reassignment')) $attributes['skip_hubspot_reassignment']=true;
                    $row->task_id=Task::create($attributes)->id;
                }
                $row->error_code=!$owner?'owner_unassigned':(!$row->task_id?'tasks_unavailable':null);
                $context['owner_name']=$owner?->name;$context['task_id']=$row->task_id;$row->context=$context;
                $targets=[];
                foreach (array_merge([CrmFollowupPolicy::INFO],$settings['interested_emails'],$owner?[$owner->email]:[]) as $address) {
                    $email=mb_strtolower(trim((string)$address));if (!filter_var($email,FILTER_VALIDATE_EMAIL)) continue;
                    $isOwner=$owner && strcasecmp($owner->email,$email)===0;
                    $targets[$email]=['is_owner'=>$isOwner,'is_interested'=>in_array($email,$settings['interested_emails'],true),'send_email'=>$isOwner || $email===CrmFollowupPolicy::INFO || (bool)$settings['email_interested']];
                }
                foreach ($targets as $email=>$target) {
                    // A represented account can never receive staff-only alerts, even if included by mistake.
                    if (User::role('Cliente')->whereRaw('LOWER(TRIM(email)) = ?',[$email])->exists()) continue;
                    $user=$policy->internalUser($email);
                    $row->recipients()->firstOrCreate(['email_hash'=>hash('sha256',$email)],$target+['email'=>$email,'user_id'=>$user?->id,
                        'notification_id'=>$user?(string)Str::uuid():null,'email_status'=>$target['send_email']?'pending':'disabled']);
                }
                $row->prepared_at=now();$row->save();return $row;
            });
            if (!$followup || $followup->error_code==='source_unavailable') return;
            foreach ($followup->recipients()->get() as $recipient) $this->recipient($recipient->id);
        } catch (\Throwable $e) {
            Log::warning('Seguimiento interno pendiente de procesar.',['followup_id'=>$id,'error_type'=>get_class($e)]);
        }
    }

    private function eligible(CrmFollowupRecipient $recipient): bool
    {
        $email=mb_strtolower(trim($recipient->email));
        if (!$this->consistent($recipient->followup,$this->source($recipient->followup))) return false;
        if (User::role('Cliente')->whereRaw('LOWER(TRIM(email)) = ?',[$email])->exists()) return false;
        return $email===CrmFollowupPolicy::INFO || in_array($email,app(CrmFollowupPolicy::class)->get()['interested_emails'],true)
            || ($recipient->is_owner && strcasecmp($this->currentOwner($recipient->followup)?->email??'',$email)===0);
    }

    private function recipient(int $id): void
    {
        $recipient=DB::transaction(function () use ($id) {
            $row=CrmFollowupRecipient::whereKey($id)->lockForUpdate()->firstOrFail();
            if (!$this->eligible($row)) { $row->update(['email_status'=>'cancelled','error_code'=>'recipient_unavailable']);return null; }
            $user=app(CrmFollowupPolicy::class)->internalUser($row->email);
            if (!$row->app_notified_at && $user && Schema::hasTable('notifications')) {
                $context=$row->followup->context;$notification=new ClientAppNotification($context['title'],$context['contact_name'].' · '.$context['description'],
                    $this->url($row->followup),'Revisar seguimiento','crm_followup',false);
                $notification->id=$row->notification_id ?: (string)Str::uuid();
                if (!$user->notifications()->whereKey($notification->id)->exists()) Notification::sendNow($user,$notification,['database']);
                $row->update(['user_id'=>$user->id,'notification_id'=>$notification->id,'app_notified_at'=>now()]);
            }
            return $row;
        });
        if (!$recipient || !$recipient->send_email) return;
        if ($recipient->email_status==='sending' && $recipient->email_started_at?->gt(now()->subMinutes(5))) return;
        if (in_array($recipient->email_status,['sending','uncertain'],true)) { $this->reconcile($recipient);return; }
        if ($recipient->email_status!=='pending') return;
        if (app(EmailDeliveryPolicy::class)->blocked($recipient->email)) { $recipient->update(['email_status'=>'suppressed','error_code'=>'email_suppressed']);return; }
        $communication=null;
        if ($recipient->is_owner && $recipient->followup->source_type==='email') {
            $source=$this->source($recipient->followup);
            if ($source && $source->status!=='deleted') $communication='De: '.$source->sender_email."\n".'Asunto: '.$source->subject."\n\n".($source->body ?: '[Revisar los adjuntos en el buzón central]').
                (data_get($source->headers,'has_attachments')?"\n\nEl correo tiene adjuntos que se conservan en el buzón central.":'');
        }
        $mail=new CrmFollowupMail($recipient->id,$recipient->followup->context,$this->url($recipient->followup),$communication);
        try { $mail->render(); }
        catch (\Throwable) { $recipient->update(['error_code'=>'preparation_failed']);return; }
        if (!CrmFollowupRecipient::whereKey($id)->where('email_status','pending')->update(['email_status'=>'sending','email_started_at'=>now(),'error_code'=>null])) return;
        try {
            $sent=Mail::to($recipient->email)->send($mail);
            $recipient->update($sent?['email_status'=>'sent','email_sent_at'=>now(),'error_code'=>null]:['email_status'=>'suppressed','error_code'=>'delivery_cancelled']);
        } catch (\Throwable) { $this->reconcile($recipient->fresh()); }
    }

    private function reconcile(CrmFollowupRecipient $recipient): void
    {
        $log=Schema::hasTable('app_mail_logs')?$recipient->mailLog:null;
        if ($log && ($log->accepted_at || in_array($log->status,['accepted','delivered','bounced','complained'],true))) $recipient->update(['email_status'=>'sent','email_sent_at'=>$log->accepted_at ?: now(),'error_code'=>null]);
        else $recipient->update(['email_status'=>'uncertain','error_code'=>'delivery_needs_review']);
    }

    public function url(CrmFollowup $followup): string { return route('communications.followups.show',$followup); }

    public function readableSource(CrmFollowup $followup)
    {
        $source=$this->source($followup);return $this->consistent($followup,$source)?$source:null;
    }

    private function consistent(CrmFollowup $followup,$source): bool
    {
        if (!$source) return false;
        $contact=match($followup->source_type){'email'=>$source->thread,'form'=>$source,'quote'=>$source->quote,default=>null};
        return $contact && (int)$contact->client_id===(int)$followup->client_id && (int)$contact->lead_id===(int)$followup->lead_id;
    }
}
