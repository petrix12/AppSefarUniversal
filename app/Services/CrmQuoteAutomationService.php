<?php
namespace App\Services;
use App\Models\{CrmQuote,CrmQuoteDelivery,CrmQuoteAutomationTask,CommunicationMessage};
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Support\Str;

class CrmQuoteAutomationService
{
    private function task(CrmQuote $quote,string $kind,string $identity,array $data=[]): ?CrmQuoteAutomationTask
    {
        if (!Schema::hasTable('crm_quote_automation_tasks')) return null;
        $task=CrmQuoteAutomationTask::firstOrCreate(['identity'=>hash('sha256',$identity)],$data+['quote_id'=>$quote->id,'kind'=>$kind]);
        if ($task->wasRecentlyCreated) \App\Jobs\ProcessCrmQuoteAutomation::dispatchAfterResponse($task->id);
        return $task;
    }
    public function sent(CrmQuoteDelivery $delivery): void
    {
        if (!Schema::hasTable('communication_messages')) return;
        app(CommunicationService::class)->quoteSent($delivery->fresh());
        $followups=app(CrmFollowupService::class);
        if ($followups->ready()) $followups->quote($delivery);
        if (!$followups->ready() && $delivery->kind==='initial' && ($delivery->quote->client?->owner_id || $delivery->quote->lead?->user_id)) {
            $this->task($delivery->quote,'seller_notice','seller:'.$delivery->id,['delivery_id'=>$delivery->id]);
        }
    }
    public function activity(CrmQuoteDelivery $delivery): void
    {
        if ($delivery->revision!==$delivery->quote->profile->revision || !app(CrmQuoteDeliveryService::class)->eligible($delivery->quote,null,true)) return;
        $this->task($delivery->quote,'activity','activity:'.$delivery->quote->id,['delivery_id'=>$delivery->id]);
    }
    public function incoming(CommunicationMessage $message): void
    {
        if (!$message->quote || $message->direction!=='in' || $message->classification==='automatic') return;
        $quote=$message->quote;
        app(CrmQuoteDeliveryService::class)->response($quote,'responded',mb_substr($message->body,0,3000),null,false);
        if (filled($message->body) && !data_get($message->headers,'content_unavailable')) {
            $this->task($quote,'reply','reply:'.$message->id,['message_id'=>$message->id,'delivery_id'=>$message->quote_delivery_id]);
        }
    }
    public function formResponse(CrmQuote $quote,string $kind,?string $body,?string $key=null): void
    {
        if (!Schema::hasTable('communication_messages')) return;
        $delivery=$quote->deliveries()->where('status','sent')->first();
        if (!$delivery) return;
        $thread=app(CommunicationService::class)->emailThread($quote->client,$quote->lead,$delivery->recipient_email,$delivery->snapshot['recipient']);
        $message=CommunicationMessage::firstOrCreate(['source_key'=>hash('sha256','form:'.$quote->id.':'.$delivery->revision.':'.$kind.':'.$body.':'.$key)], [
            'thread_id'=>$thread->id,'direction'=>'in','kind'=>'quote_response','status'=>'received','body'=>$body ?: match($kind){
                'interested'=>'Estoy interesado en el presupuesto.','question'=>'Necesito ayuda con el presupuesto.','rejected'=>'No deseo continuar con el presupuesto.',
                'unsubscribed'=>'No quiero recibir más correos.',default=>'Respuesta registrada por el equipo.'},
            'recipients'=>[config('communications.reply_to')],'sender_email'=>$delivery->recipient_email,
            'quote_id'=>$quote->id,'quote_delivery_id'=>$delivery->id,'received_at'=>now(),
            'headers'=>['form_kind'=>$kind],
        ]);
        $thread->update(['last_message_at'=>now()]);
        if ($message->wasRecentlyCreated) app(CrmFollowupService::class)->email($message);
        $this->task($quote,'reply','reply:'.$message->id,['message_id'=>$message->id,'delivery_id'=>$delivery->id]);
    }
    public function process(int $id): void
    {
        $task=DB::transaction(function () use ($id) {
            $t=CrmQuoteAutomationTask::whereKey($id)->lockForUpdate()->firstOrFail();
            if (!in_array($t->status,['pending','processing'],true) || ($t->status==='processing' && $t->leased_until?->isFuture())) return null;
            $t->update(['status'=>'processing','lease'=>(string)Str::uuid(),'leased_until'=>now()->addMinutes(10),'attempts'=>$t->attempts+1]); return $t;
        });
        if (!$task) return;
        try {
            if (!$task->quote) { $task->update(['status'=>'cancelled','leased_until'=>null]); return; }
            if ($task->kind==='activity') {
                $prior=$task->quote->deliveries()->where('trigger','activity')->first();
                if (!$prior) app(CrmQuoteDeliveryService::class)->send($task->quote,true,true);
                $prior=$task->quote->deliveries()->where('trigger','activity')->first();
                $task->update(['status'=>$prior?->status==='sent'?'sent':($prior?'uncertain':'cancelled'),'leased_until'=>null]); return;
            }
            $message=$task->kind==='seller_notice'?$this->sellerNotice($task):$this->reply($task);
            if (!$message) { $task->update(['status'=>'completed','leased_until'=>null]); return; }
            if ($task->kind==='seller_notice') $task->update(['message_id'=>$message->id]);
            $status=app(CommunicationService::class)->send($message);
            $task->update(['status'=>$status,'leased_until'=>null]);
        } catch (\Throwable $e) {
            $task->update(['status'=>'review','error_code'=>'automation_failed','leased_until'=>null]);
            \Log::warning('Automatización de presupuesto pendiente de revisión.',['task_id'=>$task->id,'error_type'=>get_class($e)]);
        }
    }
    private function sellerNotice(CrmQuoteAutomationTask $task): ?CommunicationMessage
    {
        $quote=$task->quote; $owner=$quote->client?->owner ?: $quote->lead?->assignee;
        if (!$owner || $owner->hasRole('Cliente') || !filter_var($owner->email,FILTER_VALIDATE_EMAIL)) return null;
        $delivery=$task->delivery;
        if (!$delivery || $delivery->status!=='sent') return null;
        $thread=app(CommunicationService::class)->emailThread($quote->client,$quote->lead,$delivery->recipient_email);
        return app(CommunicationService::class)->enqueue($thread,[
            'kind'=>'seller_notice','quote_id'=>$quote->id,'subject'=>'Presupuesto enviado a '.$delivery->snapshot['recipient'],
            'body'=>'Se envió a '.$delivery->snapshot['recipient'].' el presupuesto '.$quote->quote_number.' de '.$delivery->snapshot['service_name']."\n\n".
                'El proveedor aceptó el envío a '.$delivery->recipient_email.'. Puede revisar la comunicación y acompañar al representado desde la app.'."\n\n".
                url('/comunicaciones?thread='.$thread->id), 'recipients'=>[$owner->email],
        ],'seller-notice:'.$delivery->id);
    }
    private function reply(CrmQuoteAutomationTask $task): ?CommunicationMessage
    {
        $incoming=$task->message;
        if (!$incoming || $incoming->direction!=='in' || $incoming->status==='deleted') return null;
        $quote=$task->quote; $delivery=$task->delivery ?: $quote->latestSentDelivery;
        if (!$delivery) return null;
        $analysis=data_get($incoming->headers,'analysis');
        if (!is_array($analysis)) {
            $form=data_get($incoming->headers,'form_kind');
            $analysis=in_array($form,['rejected','unsubscribed'],true)
                ? ['classification'=>$form==='rejected'?'negative':'unsubscribe','confidence'=>100,'body'=>'']
                : (app(CommunicationAutomation::class)->enabled()
                    ? app(CrmQuoteCommunicationAi::class)->reply($incoming->body,$delivery->snapshot,app(CommunicationConversationContext::class)->forMessage($incoming))
                    : ['classification'=>'unknown','confidence'=>0,'body'=>'']);
            $incoming->update(['headers'=>array_merge($incoming->headers??[],['analysis'=>$analysis])]);
        }
        app(CommunicationInbox::class)->classification($incoming,$analysis['classification'],$analysis['confidence']);
        $classification=$analysis['classification'];
        if ($classification==='automatic') return null;
        if ($analysis['confidence'] < config('communications.ai_min_confidence',85) || $classification==='unknown') return null;
        if (in_array($classification,['negative','unsubscribe'],true)) {
            if ($classification==='unsubscribe') app(CrmQuoteEmailPreferences::class)->block($incoming->sender_email ?: $delivery->recipient_email);
            if ($delivery->revision===$quote->profile->revision) app(CrmQuoteDeliveryService::class)->response($quote,$classification==='negative'?'rejected':'unsubscribed',mb_substr($incoming->body,0,3000),null,false);
            return $this->negativeAlert($incoming,$quote);
        }
        if ($delivery->revision!==$quote->profile->revision || !in_array($classification,['positive','help'],true) || blank($analysis['body'])
            || app(CrmQuoteEmailPreferences::class)->blocked($delivery->recipient_email)) return null;
        if (!app(CommunicationAutomation::class)->enabled() || $incoming->handled_at
            || $incoming->thread->messages()->where('classification','unsubscribe')->where('direction','in')->where('status','!=','deleted')->exists()
            || $incoming->thread->messages()->where('reply_to_message_id',$incoming->id)->whereIn('kind',['manual','ai_reply'])->whereIn('status',['pending','processing','sent','delivered','read','uncertain'])->exists()) return null;
        if (CommunicationMessage::where('thread_id',$incoming->thread_id)->where('kind','ai_reply')->where('created_at','>=',now()->subDay())->count()>=config('communications.max_ai_replies_per_day',5)) return null;
        return app(CommunicationService::class)->enqueue($incoming->thread,[
            'kind'=>'ai_reply','quote_id'=>$quote->id,'subject'=>'Re: '.$quote->quote_number.' · '.$delivery->snapshot['service_name'],
            'body'=>$analysis['body'],'recipients'=>[$delivery->recipient_email],'sender_account_id'=>app(SellerMailAccountService::class)->forQuote($quote)?->id,
            'reply_to_message_id'=>$incoming->id,'headers'=>['in_reply_to'=>$incoming->provider_message_id],
        ],'ai-reply:'.$incoming->id);
    }
    private function negativeAlert(CommunicationMessage $incoming,CrmQuote $quote): CommunicationMessage
    {
        $user=$quote->client;
        $contract=$user?->contrato ? 'La app registra aceptación del contrato. Revisar el documento y su firma en el COS.' : 'No consta aceptación del contrato en la app. Solicitar a Sistemas la verificación y el contrato firmado.';
        if ($user && Schema::hasTable('tl_documents') && Schema::hasTable('tl_document_user_links')) {
            $count=DB::table('tl_document_user_links as l')->join('tl_documents as d','d.id','=','l.tl_document_id')->where('l.user_id',$user->id)
                ->where(fn ($q)=>$q->where('d.name','like','%contrato%')->orWhere('d.name','like','%contract%'))->count();
            $contract.=$count?' Se localizaron '.$count.' documento(s) de contrato en el COS; la firma debe ser verificada por el equipo.':' No se localizó un documento de contrato en la réplica del COS: solicitarlo a Sistemas.';
        }
        $name=$user?->name ?: $quote->lead?->nombre ?: 'Representado';
        return app(CommunicationService::class)->enqueue($incoming->thread,[
            'kind'=>'negative_alert','quote_id'=>$quote->id,'subject'=>'Requiere actuación: respuesta negativa · '.$quote->quote_number,
            'body'=>$name.' respondió negativamente al presupuesto '.$quote->quote_number.'.'."\n\n".'Respuesta recibida:'."\n".mb_substr($incoming->body,0,6000)."\n\n".
                $contract."\n\n".'Si el documento firmado no está disponible en el COS, solicitarlo a Sistemas. Por favor, revisar el expediente y los antecedentes, contactar al responsable y evaluar las medidas que correspondan.'."\n\n".
                ($user?url('/users/'.$user->id.'/edit#mystatus'):url('/comunicaciones?thread='.$incoming->thread_id)),
            'recipients'=>config('communications.negative_alert_recipients'),'reply_to_message_id'=>$incoming->id,
        ],'negative-alert:'.$incoming->id);
    }
}
