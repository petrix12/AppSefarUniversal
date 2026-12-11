<?php

namespace App\Services;

use App\Models\{CommunicationMessage, CommunicationThread, User};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ExternalCommunicationRecorder
{
    public function record(User $actor,array $data): array
    {
        $occurredAt=CarbonImmutable::parse($data['occurred_at'])->utc();
        $databaseTime=$occurredAt->setTimezone(config('app.timezone'));
        $payload=[
            'client_id'=>isset($data['client_id'])?(int)$data['client_id']:null,
            'lead_id'=>isset($data['lead_id'])?(int)$data['lead_id']:null,
            'source_slug'=>$data['source_slug'],'external_event_id'=>$data['external_event_id'],
            'conversation_id'=>$data['conversation_id'],'external_message_id'=>$data['external_message_id']??null,
            'channel'=>$data['channel'],'direction'=>$data['direction'],'body'=>$data['body'],
            'subject'=>$data['subject']??null,'occurred_at'=>$occurredAt->toIso8601String(),
            'quote_id'=>isset($data['quote_id'])?(int)$data['quote_id']:null,
        ];
        $payloadHash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        $sourceKey=hash('sha256',implode("\0",[(string)$actor->id,$data['source_slug'],$data['external_event_id']]));
        $threadIdentity=hash('sha256',implode("\0",[(string)$actor->id,$data['source_slug'],$data['conversation_id']]));
        $conversationHash=hash('sha256',$data['conversation_id']);

        return DB::transaction(function () use ($actor,$data,$payload,$payloadHash,$sourceKey,$threadIdentity,$conversationHash,$occurredAt,$databaseTime): array {
            $existing=CommunicationMessage::where('source_key',$sourceKey)->lockForUpdate()->first();
            if ($existing) {
                $existingPayloadHash=data_get($existing->headers,'external_ingestion.payload_hash');
                if (!hash_equals((string)$existingPayloadHash,$payloadHash)) {
                    throw new \RuntimeException('El ID externo del evento ya se registró con otro contenido.',409);
                }
                return ['message'=>$existing,'duplicate'=>true];
            }

            $thread=CommunicationThread::firstOrCreate(['identity'=>$threadIdentity],[
                'channel'=>$data['channel'],'external_source'=>$data['source_slug'],
                'client_id'=>$payload['client_id'],'lead_id'=>$payload['lead_id'],
                'conversation_id'=>$conversationHash,
            ]);
            $thread=CommunicationThread::whereKey($thread->id)->lockForUpdate()->firstOrFail();
            if ($thread->channel!==$data['channel'] || $thread->external_source!==$data['source_slug']
                || (int)($thread->client_id??0)!==(int)($payload['client_id']??0)
                || (int)($thread->lead_id??0)!==(int)($payload['lead_id']??0)) {
                throw new \RuntimeException('La conversación externa ya está asociada a otro contacto o canal.',409);
            }

            $message=CommunicationMessage::firstOrCreate(['source_key'=>$sourceKey],[
                'thread_id'=>$thread->id,'direction'=>$data['direction'],'kind'=>'external',
                'status'=>$data['direction']==='in'?'received':'sent','subject'=>$data['subject']??null,
                'body'=>$data['body'],'recipients'=>[],'created_by'=>$actor->id,'quote_id'=>$payload['quote_id'],
                'headers'=>['external_ingestion'=>[
                    'source_slug'=>$data['source_slug'],'external_event_id'=>$data['external_event_id'],
                    'conversation_id'=>$data['conversation_id'],'external_message_id'=>$data['external_message_id']??null,
                    'payload_hash'=>$payloadHash,
                ]],
                'received_at'=>$data['direction']==='in'?$databaseTime:null,
                'sent_at'=>$data['direction']==='out'?$databaseTime:null,
                'created_at'=>$databaseTime,'updated_at'=>$databaseTime,
            ]);
            if (!$message->wasRecentlyCreated) {
                $existingPayloadHash=data_get($message->headers,'external_ingestion.payload_hash');
                if (!hash_equals((string)$existingPayloadHash,$payloadHash)) {
                    throw new \RuntimeException('El ID externo del evento ya se registró con otro contenido.',409);
                }
                return ['message'=>$message,'duplicate'=>true];
            }
            if (!$thread->last_message_at || $occurredAt->greaterThan($thread->last_message_at)) {
                $thread->update(['last_message_at'=>$databaseTime]);
            }
            return ['message'=>$message,'duplicate'=>false];
        },3);
    }
}
