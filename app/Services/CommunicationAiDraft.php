<?php

namespace App\Services;

use App\Models\{CommunicationThread, CrmQuote, CrmQuoteDelivery};
use App\Support\QuoteMoney;
use Illuminate\Validation\ValidationException;

class CommunicationAiDraft
{
    public function __construct(private CrmQuoteCommunicationAi $ai) {}

    public function generate(CommunicationThread $thread, int $messageId, ?string $instructions = null): array
    {
        $message=$thread->messages()->whereKey($messageId)->where('direction','in')
            ->where('status','!=','deleted')->first();
        if (!$message) throw ValidationException::withMessages(['message_id'=>'Selecciona una respuesta de esta conversación.']);
        if ($message->classification==='automatic' || blank($message->body) || data_get($message->headers,'content_unavailable')) {
            throw ValidationException::withMessages(['message_id'=>'Selecciona una respuesta del representado con texto disponible.']);
        }
        if (!$message->quote_id) {
            if ($message->quote_delivery_id) throw ValidationException::withMessages(['message_id'=>'Revisa la vinculación de este correo antes de redactar.']);
            $context=app(CommunicationConversationContext::class)->forMessage($message);
            return [
                'body'=>$this->ai->draft([],$context['conversation'],['prior_unsubscribe'=>$context['prior_unsubscribe'],'today'=>$context['today']],$instructions,$context+[
                    'incoming_message'=>mb_substr($message->body,0,8000),'incoming_subject'=>$message->subject,
                ]),
                'quote_number'=>null,'version'=>null,'is_current_version'=>null,'has_opt_out'=>$context['prior_unsubscribe'],
            ];
        }
        $quote=CrmQuote::with('profile')->find($message->quote_id);
        $sameContact=$quote && (($thread->client_id && (int)$thread->client_id===(int)$quote->client_id)
            || ($thread->lead_id && (int)$thread->lead_id===(int)$quote->lead_id));
        if (!$sameContact) {
            throw ValidationException::withMessages(['message_id'=>'Selecciona una respuesta vinculada a un presupuesto de este representado.']);
        }

        $deliveries=CrmQuoteDelivery::where('crm_quote_id',$quote->id)->where('status','sent');
        if ($message->quote_delivery_id) {
            $delivery=$deliveries->whereKey($message->quote_delivery_id)->first();
        } else {
            $deliveries->where('sent_at','<=',$message->received_at ?: $message->created_at);
            if ((clone $deliveries)->distinct()->pluck('revision')->count()>1) {
                throw ValidationException::withMessages(['message_id'=>'Hay varias versiones enviadas y esta respuesta no identifica una. Revisa el presupuesto antes de redactar.']);
            }
            $delivery=$deliveries->orderByDesc('sent_at')->orderByDesc('id')->first();
        }
        if (!$delivery || !is_array($delivery->snapshot)) {
            throw ValidationException::withMessages(['message_id'=>'No se encontró la versión enviada de este presupuesto. Revísalo antes de redactar.']);
        }

        $history=$thread->messages()->where('id','<=',$message->id)
            ->where(fn ($q)=>$q->where(fn ($in)=>$in->where('direction','in')->where('status','received'))
                ->orWhere(fn ($out)=>$out->where('direction','out')->whereIn('status',['sent','delivered','read'])))
            ->whereNotIn('kind',['seller_notice','negative_alert','inbound_copy','test'])
            ->where(fn ($q)=>$q->where('quote_id',$quote->id)->orWhereNull('quote_id'))
            ->latest('id')->limit(12)->get()->reverse()->map(fn ($item)=>[
                'direction'=>$item->direction,'text'=>mb_substr((string)$item->body,0,2000),
                'classification'=>$item->classification,
            ])->values()->all();
        $hasOptOut=$thread->messages()->where('direction','in')->where('status','!=','deleted')
            ->where('classification','unsubscribe')->exists() || app(CrmQuoteEmailPreferences::class)->blocked($thread->contact_email ?: '');
        $isCurrent=$quote->profile && (int)$delivery->revision===(int)$quote->profile->revision;
        $state=['status'=>$quote->status,'is_current_version'=>(bool)$isCurrent,'prior_unsubscribe'=>$hasOptOut,
            'today'=>now('America/Caracas')->toDateString()];
        if ($isCurrent) {
            $paid=$quote->paidCents();
            $state['paid']=QuoteMoney::decimal($paid);
            $state['balance']=QuoteMoney::decimal(max(0,QuoteMoney::cents($quote->total)-$paid));
        }

        return [
            'body'=>$this->ai->draft($delivery->snapshot,$history,$state,$instructions),
            'quote_number'=>$delivery->snapshot['number'] ?? $quote->quote_number,
            'version'=>(int)$delivery->revision,
            'is_current_version'=>(bool)$isCurrent,
            'has_opt_out'=>$hasOptOut,
        ];
    }
}
