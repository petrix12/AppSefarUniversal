<?php
namespace App\Services;
use App\Models\{CommunicationMessage, CommunicationThread, CrmQuoteDelivery, User, Lead};
use Illuminate\Support\Str;

class CommunicationInboundEmail
{
    public function record(array $email): ?CommunicationMessage
    {
        $from=mb_strtolower(trim($email['from']??''));
        if (!filter_var($from,FILTER_VALIDATE_EMAIL) || blank($email['message_id']??null)) return null;
        $identity=hash('sha256','email|'.config('communications.reply_to').'|'.trim($email['message_id'],"<> \t\r\n"));
        if ($existing=CommunicationMessage::where('source_key',$identity)->first()) return $existing;
        $references=$this->references(implode(' ',[$email['in_reply_to']??'',$email['references']??'']));
        $original=$references ? CommunicationMessage::where('direction','out')->whereNotIn('kind',['seller_notice','negative_alert','inbound_copy','test'])->whereHas('thread',fn ($q)=>$q->where('channel','email'))
            ->where(fn ($q)=>$q->whereIn('provider_message_id',$references)->orWhereHas('mailLog',fn ($m)=>$m->whereIn('provider_message_id',$references)))
            ->latest('id')->limit(20)->get()->first(fn ($m)=>in_array($from,array_map(fn ($email)=>mb_strtolower(trim($email)),$m->recipients),true)) : null;
        $delivery=$original?->quote_delivery_id ? CrmQuoteDelivery::find($original->quote_delivery_id) : null;
        if (!$original && $references) $delivery=CrmQuoteDelivery::where('status','sent')->whereRaw('LOWER(recipient_email) = ?',[$from])
            ->whereHas('quote')->whereHas('mailLog',fn ($m)=>$m->whereIn('provider_message_id',$references))->latest('id')->first();
        if (!$delivery && !$original?->quote_id && preg_match('/\bCOT-\d{4}-\d{6,}\b/',$email['subject']??'',$match)) {
            $delivery=CrmQuoteDelivery::where('status','sent')->whereRaw('LOWER(recipient_email) = ?',[$from])
                ->whereHas('quote',fn ($q)=>$q->where('quote_number',$match[0]))->latest('id')->first();
        }
        if (!$original && !$delivery) {
            $clients=User::whereRaw('LOWER(TRIM(email)) = ?',[$from])->whereHas('roles',fn ($r)=>$r->where('name','Cliente'))->limit(2)->get();
            $leads=$clients->isEmpty()?Lead::whereRaw('LOWER(TRIM(email)) = ?',[$from])->limit(2)->get():collect();
            if ($clients->count()!==1 && $leads->count()!==1) return null;
            $thread=app(CommunicationService::class)->emailThread($clients->count()===1?$clients->first():null,$leads->count()===1?$leads->first():null,$from);
        } else {
            $thread=$original?->thread ?: app(CommunicationService::class)->emailThread($delivery->quote->client,$delivery->quote->lead,$from,$delivery->snapshot['recipient']);
        }
        $auto=filled($email['auto_submitted']??null) && strtolower(trim($email['auto_submitted']))!=='no';
        $auto=$auto || in_array(strtolower($email['precedence']??''),['bulk','list','junk'],true) || preg_match('/(?:mailer-daemon|postmaster)@/i',$from);
        $quoteId=$original?->quote_id ?: $delivery?->crm_quote_id;
        $row=CommunicationMessage::firstOrCreate(['source_key'=>$identity],[
            'thread_id'=>$thread->id,'direction'=>'in','kind'=>$quoteId?'quote_response':'manual','status'=>'received',
            'sender_email'=>$from,'subject'=>Str::limit(trim(preg_replace('/[\r\n]+/',' ',$email['subject']??'')),250,''),
            'body'=>mb_substr($this->newText($email['body']??''),0,20000),'recipients'=>[config('communications.reply_to')],
            'provider_message_id'=>Str::limit(trim($email['message_id'],'<> '),250,''),'headers'=>array_intersect_key($email,array_flip(['in_reply_to','references','auto_submitted','precedence','has_attachments','content_unavailable'])),
            'quote_id'=>$quoteId,'quote_delivery_id'=>$delivery?->id ?: $original?->quote_delivery_id,
            'classification'=>$auto?'automatic':null,'received_at'=>$email['received_at']??now(),
        ]);
        $thread->update(['last_message_at'=>now()]);
        if ($row->wasRecentlyCreated && !$auto) app(CommunicationAutomation::class)->received($row);
        if ($row->wasRecentlyCreated && !$auto && $quoteId) app(CrmQuoteAutomationService::class)->incoming($row);
        return $row;
    }
    private function references(string $headers): array
    {
        preg_match_all('/<([^<>\s]+)>/',$headers,$matches);
        $ids=$matches[1]?:preg_split('/\s+/',trim($headers)); $result=[];
        foreach (array_slice($ids,0,30) as $id) {
            if (!$id || strlen($id)>255) continue;
            $result[]=$id;
            if (preg_match('/^([^@]+)@(?:[^@.]+\.)*amazonses\.com$/i',$id,$ses)) $result[]=$ses[1];
        }
        return array_values(array_unique($result));
    }
    private function newText(string $body): string
    {
        $body=trim(str_replace(["\r\n","\r"],"\n",$body));
        // Do not classify the quoted proposal or older answers as the new response.
        $parts=preg_split('/\n(?:On .{0,300}wrote:|El .{0,300}escribi[oó]:|[-_]{3,}\s*(?:Original Message|Mensaje original)).*/iu',$body,2);
        $new=$parts[0]??$body;
        $new=implode("\n",array_filter(explode("\n",$new),fn ($line)=>!str_starts_with(ltrim($line),'>')));
        return trim($new);
    }
}
