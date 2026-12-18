<?php

namespace App\Services;

use App\Models\{CommunicationMessage, CommunicationMailAccount, Setting};
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Support\Str;

class CommunicationAutomation
{
    public function enabled(): bool { return !Schema::hasTable('settings') || (string)Setting::get('communications.auto_reply_enabled','1')==='1'; }
    public function fromApp(): bool { return Schema::hasTable('settings') && Setting::get('communications.auto_reply_sender','responsible')==='app'; }
    public function received(CommunicationMessage $message): void
    {
        if ($message->direction!=='in' || $message->classification==='automatic' || $message->thread->channel!=='email' || filled($message->thread->external_source)) return;
        $thread=$message->thread;
        $followups=app(CrmFollowupService::class);
        if ($followups->ready()) $followups->email($message);
        $owner=$thread->client?->owner ?: $thread->lead?->assignee;
        if (!$followups->ready() && $owner && !$owner->hasRole('Cliente') && filter_var($owner->email,FILTER_VALIDATE_EMAIL)) {
            $copy=app(CommunicationService::class)->enqueue($thread,[
                'kind'=>'inbound_copy','subject'=>Str::limit('Correo recibido de '.($thread->client?->name ?: $thread->lead?->nombre ?: $message->sender_email),170,''),
                'body'=>'De: '.$message->sender_email."\n".'Asunto: '.$message->subject."\n\n".($message->body ?: '[Respuesta sin texto disponible; revisar los adjuntos en el buzón]').
                    (data_get($message->headers,'has_attachments')?"\n\nEste correo contiene archivos adjuntos que se conservan en el buzón central.":'')."\n\n".
                    'Revisar y responder desde la app: '.url('/comunicaciones?thread='.$thread->id),
                'recipients'=>[$owner->email],'reply_to_message_id'=>$message->id,
            ],'inbound-copy:'.$message->id);
            if ($copy->wasRecentlyCreated) \App\Jobs\SendCommunication::dispatchAfterResponse($copy->id);
        }
        if ($message->quote_id || !Schema::hasTable('communication_automation_tasks')) return;
        DB::table('communication_automation_tasks')->insertOrIgnore(['message_id'=>$message->id,'status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
        $id=DB::table('communication_automation_tasks')->where('message_id',$message->id)->value('id');
        \App\Jobs\ProcessCommunicationAutomation::dispatchAfterResponse($id);
    }
    public function process(int $id): void
    {
        $task=DB::transaction(function () use ($id) {
            $row=DB::table('communication_automation_tasks')->where('id',$id)->lockForUpdate()->first();
            if (!$row || !in_array($row->status,['pending','processing'],true) || ($row->status==='processing' && $row->leased_until && now()->lt($row->leased_until))) return null;
            DB::table('communication_automation_tasks')->where('id',$id)->update(['status'=>'processing','leased_until'=>now()->addMinutes(10),'updated_at'=>now()]);
            return $row;
        });
        if (!$task) return;
        $status='review';
        try {
            $incoming=CommunicationMessage::find($task->message_id);
            if (!$incoming || !$this->enabled() || $incoming->status==='deleted' || $incoming->handled_at || $incoming->classification==='automatic') $status='cancelled';
            elseif (filled($incoming->body) && !data_get($incoming->headers,'content_unavailable')
                && !app(CrmQuoteEmailPreferences::class)->blocked($incoming->thread->contact_email ?: $incoming->sender_email ?: '')) {
                $context=app(CommunicationConversationContext::class)->forMessage($incoming);
                $analysis=data_get($incoming->headers,'analysis');
                if (!is_array($analysis)) {
                    $analysis=app(CrmQuoteCommunicationAi::class)->reply($incoming->body,[],$context);
                    $incoming->update(['headers'=>array_merge($incoming->headers??[],['analysis'=>$analysis])]);
                }
                app(CommunicationInbox::class)->classification($incoming,$analysis['classification'],$analysis['confidence']);
                $already=$incoming->thread->messages()->where('direction','out')->where('reply_to_message_id',$incoming->id)->whereIn('kind',['manual','ai_reply'])->whereIn('status',['pending','processing','sent','delivered','read','uncertain'])->exists();
                $limit=$incoming->thread->messages()->where('kind','ai_reply')->where('created_at','>=',now()->subDay())->count()>=config('communications.max_ai_replies_per_day',5);
                if ($already) $status='completed';
                elseif (!$context['prior_unsubscribe'] && !$limit && $analysis['confidence']>=config('communications.ai_min_confidence',85)
                    && in_array($analysis['classification'],['positive','help'],true) && filled($analysis['body'])) {
                    $ownerId=$incoming->thread->client?->owner_id ?: $incoming->thread->lead?->user_id;
                    $account=$ownerId?CommunicationMailAccount::where('user_id',$ownerId)->first():null;
                    $reply=app(CommunicationService::class)->enqueue($incoming->thread,[
                        'kind'=>'ai_reply','subject'=>Str::limit('Re: '.($incoming->subject ?: 'Su comunicación con Sefar Universal'),180,''),
                        'body'=>$analysis['body'],'recipients'=>[$incoming->sender_email], 'sender_account_id'=>$account?->ready()?$account->id:null,
                        'reply_to_message_id'=>$incoming->id,'headers'=>['in_reply_to'=>$incoming->provider_message_id],
                    ],'ai-reply:'.$incoming->id);
                    $status=app(CommunicationService::class)->send($reply);
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('Respuesta automática pendiente de revisión.',['task_id'=>$id,'error_type'=>get_class($e)]);
        }
        if ($status==='review' && isset($incoming) && $incoming && app(CommunicationInbox::class)->ready()) $incoming->forceFill(['attention_required'=>true])->save();
        DB::table('communication_automation_tasks')->where('id',$id)->update(['status'=>$status,'leased_until'=>null,'updated_at'=>now()]);
    }
}
