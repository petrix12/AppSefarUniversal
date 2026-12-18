<?php

namespace App\Services;

use App\Models\{CommunicationMessage, CommunicationThread, User};
use Illuminate\Support\Facades\Schema;

class CommunicationInbox
{
    public const FOLDERS = ['all'=>'Todas las conversaciones','unread'=>'Sin leer','read'=>'Leídas',
        'unattended'=>'Sin atender','unanswered'=>'Sin respuesta','answered'=>'Respondidas','ai_answered'=>'Respondidas con IA',
        'human_answered'=>'Respondidas por el equipo','attention'=>'Requieren atención','handled'=>'Atendidas',
        'replies'=>'Respuestas a presupuestos','negative'=>'Respuestas negativas','review'=>'Revisión humana',
        'failed'=>'Envíos con incidencias','automatic'=>'Mensajes automáticos','sent'=>'Enviados'];

    public function ready(): bool { return Schema::hasColumn('communication_messages', 'read_at'); }
    public function human($query) { return $query->where('direction','in')->where('status','!=','deleted')
        ->where(fn ($q)=>$q->whereNull('classification')->orWhere('classification','!=','automatic')); }

    public function filter($query, string $folder)
    {
        if ($folder==='all') return $query;
        if ($folder==='sent') return $query->whereHas('messages', fn ($m)=>$m->where('direction','out')->whereNotIn('kind',['seller_notice','negative_alert','inbound_copy','test']));
        if ($folder==='failed') return $query->whereHas('messages', fn ($m)=>$m->where('direction','out')->whereIn('status',['failed','uncertain']));
        if ($folder==='automatic') return $query->whereHas('messages', fn ($m)=>$m->where('direction','in')->where('classification','automatic')->where('status','!=','deleted'));
        if ($folder==='replies') return $query->whereHas('messages', fn ($m)=>$this->human($m)->whereNotNull('quote_id'));
        if (!$this->ready()) return $query->whereHas('messages', fn ($m)=>$this->human($m)->whereNull('handled_at'));
        if ($folder==='unread') return $query->whereHas('messages', fn ($m)=>$this->human($m)->whereNull('read_at'));
        if ($folder==='unattended') return $query->whereHas('messages', fn ($m)=>$this->human($m)->whereNull('handled_at'));
        if ($folder==='attention' || $folder==='review') return $query->whereHas('messages', fn ($m)=>$this->human($m)->whereNull('handled_at')
            ->where(fn ($r)=>$r->where('attention_required',true)->orWhereNull('classification')->orWhere('classification','unknown')));
        if ($folder==='negative') return $query->whereHas('messages', fn ($m)=>$this->human($m)->whereIn('classification',['negative','unsubscribe']));
        if ($folder==='read') $query->whereDoesntHave('messages', fn ($m)=>$this->human($m)->whereNull('read_at'));
        return $query->whereHas('latestIncoming', function ($m) use ($folder) {
            match ($folder) {
                'read'=>$m->whereNotNull('read_at'), 'handled'=>$m->whereNotNull('handled_at'),
                'unanswered'=>$m->whereNull('responded_at'), 'answered'=>$m->whereNotNull('responded_at'),
                'ai_answered'=>$m->whereHas('response',fn ($r)=>$r->where('kind','ai_reply')),
                'human_answered'=>$m->whereHas('response',fn ($r)=>$r->where('kind','manual')),
                default=>null,
            };
        });
    }
    public function counts(User $actor): array
    {
        if (!Schema::hasTable('communication_messages') || !app(CommunicationAccess::class)->allowed($actor)) return ['unread'=>0,'unattended'=>0,'pending'=>0];
        $base=app(CommunicationAccess::class)->scope(CommunicationThread::query(),$actor);
        $pending=(clone $base)->whereHas('messages',fn ($m)=>$this->human($m)->where(fn ($m)=>$m->whereNull('handled_at')
            ->when($this->ready(),fn ($m)=>$m->orWhereNull('read_at'))))->count();
        return ['unread'=>$this->filter(clone $base,'unread')->count(), 'unattended'=>$this->filter(clone $base,'unattended')->count(),'pending'=>$pending];
    }
    public function prioritizeContacts($query, User $actor): void
    {
        if (!$this->ready() || !app(CommunicationAccess::class)->allowed($actor)) return;
        $threads=app(CommunicationAccess::class)->scope(CommunicationThread::query(),$actor)->select('communication_threads.id')->whereColumn('client_id','users.id');
        $unread=$this->human(CommunicationMessage::query())->whereNull('read_at')->whereIn('thread_id',$threads);
        $query->selectSub((clone $unread)->selectRaw('COUNT(*)'),'unread_message_count');
        $query->selectSub((clone $unread)->select('thread_id')->orderBy('id')->limit(1),'first_unread_thread_id');
        $query->orderByDesc('unread_message_count');
    }
    public function read($messages, User $actor): void
    {
        if (!$this->ready()) return;
        $this->human(CommunicationMessage::whereIn('id',$messages->modelKeys()))->whereNull('read_at')->update(['read_at'=>now(),'read_by'=>$actor->id]);
        foreach ($messages as $message) if ($message->direction==='in' && !$message->read_at) $message->forceFill(['read_at'=>now(),'read_by'=>$actor->id]);
    }
    public function classification(CommunicationMessage $message, string $classification, int $confidence): void
    {
        $fields=['classification'=>$classification,'confidence'=>$confidence];
        if ($this->ready()) $fields['attention_required']=$confidence<config('communications.ai_min_confidence',85) || in_array($classification,['help','negative','unsubscribe','unknown'],true);
        // System-owned state must survive a worker's cached, pre-migration column list.
        $message->forceFill($fields)->save();
    }
    public function replied(CommunicationMessage $outgoing): void
    {
        if (!$this->ready() || !in_array($outgoing->kind,['manual','ai_reply'],true) || !$outgoing->reply_to_message_id) return;
        $parent=CommunicationMessage::whereKey($outgoing->reply_to_message_id)->where('thread_id',$outgoing->thread_id)->where('direction','in')->first();
        if (!$parent) return;
        $fields=['responded_at'=>$outgoing->sent_at ?: now(),'responded_by'=>$outgoing->created_by,'response_message_id'=>$outgoing->id];
        if ($outgoing->kind==='manual' || !$parent->attention_required) $fields+=['handled_at'=>now(),'handled_by'=>$outgoing->created_by,'attention_required'=>false];
        if ($outgoing->kind==='manual' && !$parent->read_at) $fields+=['read_at'=>now(),'read_by'=>$outgoing->created_by];
        $parent->forceFill($fields)->save();
    }
}
