<?php

namespace App\Services;

use App\Models\{CommunicationMessage, CommunicationThread, WhatsappQrAccount};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\Rule;
use RuntimeException;

class WhatsappQrMessaging
{
    public const WORKSPACE='00000000-0000-4000-8000-000000000001';

    public function __construct(private WhatsappQrGateway $gateway) {}

    public function sync(WhatsappQrAccount $account,int $limit=50): int
    {
        if (!$account->enabled) return 0;
        $limit=max(1,min(50,$limit));
        $initialCursor=(int)$account->event_cursor;
        $batch=$this->gateway->request($account,'GET','/events',['after'=>$initialCursor,'limit'=>$limit]);
        $validation=Validator::make($batch,[
            'events'=>['present','array','max:'.$limit], 'next_cursor'=>['required','integer','min:'.$initialCursor],
            'events.*'=>['array:cursor,event_id,remote_jid,phone,body,occurred_at,direction,external_message_id,request_id'],
            'events.*.cursor'=>['required','integer','min:'.($initialCursor+1)],
            'events.*.event_id'=>['required','string','max:100'],
            'events.*.remote_jid'=>['required','string','regex:/^[0-9]{5,25}@(s\.whatsapp\.net|lid)$/D'],
            'events.*.phone'=>['nullable','string','regex:/^[0-9]{5,20}$/D'],
            'events.*.body'=>['required','string','max:20000'],
            'events.*.occurred_at'=>['required','date','before_or_equal:'.now()->addMinutes(5)->toIso8601String()],
            'events.*.direction'=>['required',Rule::in(['in','out'])],
            'events.*.external_message_id'=>['required','string','max:150'],
            'events.*.request_id'=>['nullable','uuid'],
        ]);
        if ($validation->fails()) throw new RuntimeException('El puente QR devolvió un lote no válido.');
        $previous=$initialCursor;
        foreach ($batch['events'] as $event) {
            if ($event['cursor']<=$previous) throw new RuntimeException('El puente QR devolvió un cursor no válido.');
            $previous=(int)$event['cursor'];
        }
        if ((int)$batch['next_cursor']!==$previous) throw new RuntimeException('El puente QR devolvió un cursor no válido.');
        return DB::transaction(function () use ($account,$batch,$initialCursor,$previous) {
            $locked=WhatsappQrAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            if (!$locked->enabled || $locked->event_cursor!==$initialCursor) return 0;
            $count=0;
            foreach ($batch['events'] as $event) {
                $identity=hash('sha256','whatsapp-qr|'.$account->id.'|'.$event['remote_jid']);
                $thread=CommunicationThread::firstOrCreate(['identity'=>$identity],[
                    'channel'=>'whatsapp','whatsapp_qr_account_id'=>$account->id,'workspace_id'=>self::WORKSPACE,
                    'connection_id'=>$account->uuid,'conversation_id'=>hash('sha256',$event['remote_jid']),
                    'contact_id'=>hash('sha256',$event['remote_jid']),
                    'contact_name'=>'WhatsApp '.($event['phone']??substr(strstr($event['remote_jid'],'@',true),-4)),
                ]);
                if ((int)$thread->whatsapp_qr_account_id!==(int)$account->id || $thread->connection_id!==$account->uuid || $thread->channel!=='whatsapp') throw new RuntimeException('La conversación no pertenece a este número QR.');
                $at=CarbonImmutable::parse($event['occurred_at'])->setTimezone(config('app.timezone'));
                if ($event['direction']==='out') {
                    $sent=$thread->messages()->where('direction','out')->where(function ($query) use ($event) {
                        $query->where('provider_message_id',$event['external_message_id']);
                        if (!empty($event['request_id'])) $query->orWhere('lease',$event['request_id']);
                    })->lockForUpdate()->first();
                    if ($sent) {
                        if ($sent->body!==$event['body']) throw new RuntimeException('Un envío QR confirmado no coincide con el evento recibido.');
                        $sent->update(['status'=>'sent','provider_message_id'=>$event['external_message_id'],'sent_at'=>$at,'error_code'=>null,'leased_until'=>null]);
                        app(CommunicationInbox::class)->replied($sent);
                        if (!$thread->last_message_at || $at->greaterThan($thread->last_message_at)) $thread->update(['last_message_at'=>$at]);
                        continue;
                    }
                }
                $fingerprint=hash('sha256',json_encode([$event['remote_jid'],$event['direction'],$event['body'],$at->toIso8601String(),$event['external_message_id']],JSON_THROW_ON_ERROR));
                $message=CommunicationMessage::firstOrCreate(['source_key'=>hash('sha256','whatsapp-qr|'.$account->id.'|'.$event['event_id'])],[
                    'thread_id'=>$thread->id,'direction'=>$event['direction'],'kind'=>'whatsapp_qr','status'=>$event['direction']==='in'?'received':'sent',
                    'body'=>$event['body'],'recipients'=>[], 'headers'=>['whatsapp_qr'=>[
                        'account_id'=>$account->id,'remote_jid'=>$event['remote_jid'],'phone'=>$event['phone']??null,'fingerprint'=>$fingerprint,
                    ]], 'provider_message_id'=>$event['external_message_id'],
                    'received_at'=>$event['direction']==='in'?$at:null,'sent_at'=>$event['direction']==='out'?$at:null,
                ]);
                if (!hash_equals((string)data_get($message->headers,'whatsapp_qr.fingerprint'),$fingerprint)) throw new RuntimeException('Un evento QR ya se había recibido con otros datos.');
                if (!$thread->last_message_at || $at->greaterThan($thread->last_message_at)) $thread->update(['last_message_at'=>$at]);
                if ($message->wasRecentlyCreated) $count++;
            }
            $locked->update(['event_cursor'=>$previous,'last_synced_at'=>now()]);
            return $count;
        });
    }

    public function send(CommunicationMessage $message): string
    {
        $thread=$message->thread;
        $account=WhatsappQrAccount::findOrFail($thread->whatsapp_qr_account_id);
        if (trim($message->body)==='' || mb_strlen($message->body)>4000) {
            $message->update(['status'=>'failed','error_code'=>'whatsapp_qr_invalid_text','leased_until'=>null]);
            return 'failed';
        }
        if (!$account->enabled || !$this->gateway->ready() || $thread->connection_id!==$account->uuid || $thread->workspace_id!==self::WORKSPACE) {
            $message->update(['status'=>'failed','error_code'=>'whatsapp_qr_disabled','leased_until'=>null]);
            return 'failed';
        }
        $incoming=$thread->messages()->where('direction','in')->where('kind','whatsapp_qr')->where('status','!=','deleted')->latest('id')->first();
        $remote=$incoming?data_get($incoming->headers,'whatsapp_qr.remote_jid'):null;
        if (!$remote || !preg_match('/^[0-9]{5,25}@(s\.whatsapp\.net|lid)$/D',$remote) || (int)data_get($incoming->headers,'whatsapp_qr.account_id')!==(int)$account->id) throw new RuntimeException('Esta conversación no tiene un destinatario QR confirmado.');
        app(ClientRestrictionService::class)->assertContactDeliverable(['phone'=>data_get($incoming->headers,'whatsapp_qr.phone')]);
        try {
            $result=$this->gateway->request($account,'POST','/messages',[
                'request_id'=>$message->lease,'remote_jid'=>$remote,'text'=>$message->body,
            ]);
            $status=in_array($result['status']??null,['sent','failed','uncertain'],true)?$result['status']:'uncertain';
        } catch (\Throwable $exception) { $result=[]; $status='uncertain'; }
        $id=$result['id']??null;
        return DB::transaction(function () use ($message,$status,$id) {
            $current=CommunicationMessage::whereKey($message->id)->lockForUpdate()->firstOrFail();
            // An authenticated event can confirm delivery while the HTTP caller is still waiting.
            if ($current->status==='sent' && $current->provider_message_id) return 'sent';
            $current->update(['status'=>$status,'provider_message_id'=>is_string($id)&&strlen($id)<=150?$id:null,
                'sent_at'=>$status==='sent'?now():null,'error_code'=>$status==='sent'?null:'whatsapp_qr_unconfirmed','leased_until'=>null]);
            if ($status==='sent') app(CommunicationInbox::class)->replied($current);
            return $status;
        });
    }
}
