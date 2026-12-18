<?php

namespace App\Services;

use App\Models\{CommunicationMessage, CrmQuoteDelivery};
use Illuminate\Support\Facades\Schema;

class CommunicationConversationContext
{
    public function forMessage(CommunicationMessage $message): array
    {
        $thread=$message->thread;
        $history=$thread->messages()->where('id','<=',$message->id)->whereNotIn('kind',['seller_notice','negative_alert','inbound_copy','test'])
            ->whereIn('status',['received','sent','delivered','read'])->latest('id')->limit(12)->get()->reverse()->map(fn ($m)=>[
                'direction'=>$m->direction,'subject'=>$m->subject,'body'=>mb_substr((string)$m->body,0,2000),
                'kind'=>$m->kind,'date'=>($m->received_at ?: $m->sent_at ?: $m->created_at)?->toIso8601String(),
            ])->values()->all();
        $quotes=[];
        if (($thread->client_id || $thread->lead_id) && Schema::hasTable('crm_quote_deliveries')) {
            $deliveries=CrmQuoteDelivery::where('status','sent')->where('sent_at','<=',$message->received_at ?: $message->created_at)
                ->whereHas('quote',fn ($q)=>$thread->client_id?$q->where('client_id',$thread->client_id):$q->where('lead_id',$thread->lead_id))
                ->with('quote.profile')->orderByDesc('sent_at')->orderByDesc('id')->limit(20)->get()->unique('crm_quote_id')->take(5);
            foreach ($deliveries as $delivery) $quotes[]=[
                'number'=>$delivery->snapshot['number']??null,'service'=>$delivery->snapshot['service_name']??null,
                'sent_at'=>$delivery->sent_at?->toIso8601String(),'version'=>$delivery->revision,
                'is_current_version'=>(int)$delivery->revision===(int)$delivery->quote?->profile?->revision,
                'status'=>$delivery->quote?->status,'total'=>$delivery->snapshot['total']??null,'currency'=>$delivery->snapshot['currency']??null,
                'approved_email'=>mb_substr($delivery->snapshot['content']['email_body']??'',0,5000),
            ];
        }
        return ['represented_name'=>$thread->client?->name ?: $thread->lead?->nombre ?: $thread->contact_name,
            'conversation'=>$history,'sent_quotes'=>$quotes,'today'=>now('America/Caracas')->toDateString(),
            'prior_unsubscribe'=>$thread->messages()->where('direction','in')->where('classification','unsubscribe')->where('status','!=','deleted')->exists()
                || app(CrmQuoteEmailPreferences::class)->blocked($thread->contact_email ?: '')];
    }
}
