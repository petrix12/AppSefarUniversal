<?php
namespace App\Services;
use App\Models\{CommunicationThread, CommunicationMessage, BrightbeanMessage, BrightbeanOutboundMessage, CrmQuote, CrmQuoteDelivery, User, Lead};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommunicationService
{
    public function ready(): bool { return Schema::hasTable('communication_messages'); }

    public function emailThread(?User $client, ?Lead $lead=null, ?string $email=null, ?string $name=null): CommunicationThread
    {
        $email=mb_strtolower(trim($email ?: $client?->email ?: $lead?->email ?: ''));
        $identity=hash('sha256','email|'.($client?'user:'.$client->id:($lead?'lead:'.$lead->id:$email)));
        return CommunicationThread::firstOrCreate(['identity'=>$identity],['channel'=>'email','client_id'=>$client?->id,'lead_id'=>$lead?->id,
            'contact_name'=>$name ?: $client?->name ?: $lead?->nombre,'contact_email'=>$email]);
    }

    public function quoteSent(CrmQuoteDelivery $delivery): void
    {
        if (!$this->ready()) return;
        $quote=$delivery->quote; $snapshot=$delivery->snapshot;
        $thread=$this->emailThread($quote->client,$quote->lead,$delivery->recipient_email,$snapshot['recipient']);
        $message=CommunicationMessage::firstOrCreate(['source_key'=>hash('sha256','quote-delivery:'.$delivery->id)], [
            'thread_id'=>$thread->id,'direction'=>'out','kind'=>'quote','status'=>'sent','quote_id'=>$quote->id,'quote_delivery_id'=>$delivery->id,
            'subject'=>$delivery->mailLog?->subject ?: 'Presupuesto '.$snapshot['number'],'body'=>app(CrmQuoteTemplates::class)->personalize($delivery->message_body ?: $snapshot['content']['email_body'],$snapshot),
            'recipients'=>[$delivery->recipient_email],'sender_account_id'=>$delivery->sender_account_id,
            'sender_email'=>$delivery->mailLog?->from_email,
            'app_mail_log_id'=>$delivery->app_mail_log_id,'provider_message_id'=>$delivery->mailLog?->provider_message_id,'sent_at'=>$delivery->sent_at,
        ]);
        $thread->update(['last_message_at'=>$message->sent_at ?: now()]);
    }

    public function enqueue(CommunicationThread $thread, array $data, string $identity): CommunicationMessage
    {
        $row=CommunicationMessage::firstOrCreate(['source_key'=>hash('sha256',$identity)],$data+[
            'thread_id'=>$thread->id,'direction'=>'out','status'=>'pending','body'=>'','recipients'=>[$thread->contact_email]]);
        $thread->update(['last_message_at'=>now()]);
        return $row;
    }

    public function send(CommunicationMessage $message): string
    {
        $claimed=DB::transaction(function () use ($message) {
            $row=CommunicationMessage::whereKey($message->id)->lockForUpdate()->firstOrFail();
            // A terminated SMTP call may already have been accepted. Never automatically repeat it.
            if ($row->status!=='pending') return null;
            $row->update(['status'=>'processing','lease'=>(string)Str::uuid(),'leased_until'=>now()->addMinutes(10),'attempts'=>$row->attempts+1]);
            return $row;
        });
        if (!$claimed) return $message->fresh()->status;
        try {
            $thread=$claimed->thread;
            $sharedAutomatic=$claimed->kind==='ai_reply' && app(CommunicationAutomation::class)->fromApp();
            $sharedSender=($claimed->kind==='manual' && data_get($claimed->headers,'sender')==='app') || $sharedAutomatic;
            if ($claimed->kind==='ai_reply' && !app(CommunicationAutomation::class)->enabled()) { $claimed->update(['status'=>'cancelled','error_code'=>'automatic_replies_disabled','leased_until'=>null]);return 'cancelled'; }
            if ($sharedAutomatic) {
                if (!app(SharedCommunicationMail::class)->ready()) throw ValidationException::withMessages(['account'=>'El buzón compartido necesita una prueba de envío.']);
                $claimed->update(['sender_account_id'=>null]);$claimed->unsetRelation('senderAccount');
            }
            $internal=in_array($claimed->kind,['seller_notice','negative_alert','inbound_copy'],true);
            if ($claimed->kind==='inbound_copy') {
                $owner=$thread->client?->owner ?: $thread->lead?->assignee;
                if (!$owner || $owner->hasRole('Cliente') || !filter_var($owner->email,FILTER_VALIDATE_EMAIL)) {
                    $claimed->update(['status'=>'cancelled','leased_until'=>null]); return 'cancelled';
                }
                $claimed->update(['recipients'=>[$owner->email]]);
            }
            if ($claimed->kind==='manual' && $claimed->created_by) {
                $actor=User::findOrFail($claimed->created_by); app(CommunicationAccess::class)->thread($actor,$thread);
            }
            if ($sharedSender && !$sharedAutomatic) {
                abort_unless(isset($actor) && app(CommunicationAccess::class)->administrator($actor) && !$claimed->sender_account_id && $thread->channel==='email',403);
                app(SharedCommunicationMail::class)->accountFor($actor,'app');
            }
            if (!$internal && $thread->client) app(ClientRestrictionService::class)->assertDeliverable($thread->client);
            if ($thread->whatsapp_qr_account_id) return app(WhatsappQrMessaging::class)->send($claimed);
            if ($thread->channel!=='email') {
                $target=BrightbeanMessage::where('workspace_id',$thread->workspace_id)->where('conversation_id',$thread->conversation_id)
                    ->where('connection_id',$thread->connection_id)->where('contact_id',$thread->contact_id)
                    ->where('platform',$thread->channel)->where('internal',false)->where('status','!=','deleted')->latest('id')->firstOrFail();
                app(ClientRestrictionService::class)->assertContactDeliverable($target->contact ?? []);
                $outbound=BrightbeanOutboundMessage::firstOrCreate(['request_id'=>$claimed->lease],[
                    'created_by_user_id'=>$claimed->created_by ?: 0,'workspace_id'=>$thread->workspace_id,'conversation_id'=>$thread->conversation_id,
                    'contact_id'=>$thread->contact_id,'connection_id'=>$thread->connection_id,'text'=>$claimed->body]);
                $claimed->update(['brightbean_outbound_id'=>$outbound->id,'status'=>'queued','leased_until'=>null]);
                return 'queued';
            }
            $account=$claimed->senderAccount;
            $currentEmail=$thread->client?->email ?: $thread->lead?->email ?: $thread->contact_email;
            if (in_array($claimed->kind,['ai_reply','balance_reminder'],true)
                && collect($claimed->recipients)->contains(fn ($email)=>app(CrmQuoteEmailPreferences::class)->blocked($email))) {
                $claimed->update(['status'=>'cancelled','error_code'=>'recipient_opted_out','leased_until'=>null]); return 'cancelled';
            }
            if ($claimed->kind==='manual' && count($claimed->recipients)===1 && mb_strtolower(trim($claimed->recipients[0]))!==mb_strtolower(trim($currentEmail))) {
                throw ValidationException::withMessages(['contact'=>'Cambió el correo del contacto; revise el destinatario antes de volver a enviar.']);
            }
            if ($account && !$account->ready()) throw ValidationException::withMessages(['account'=>'La cuenta de correo necesita una prueba de envío.']);
            if ($claimed->kind==='manual' && !$sharedSender && (!$account?->ready() || (isset($actor) && (int)$account->user_id!==(int)$actor->id))) throw ValidationException::withMessages(['account'=>'Configure y pruebe su correo antes de enviar.']);
            $mailer=$sharedSender ? app(SharedCommunicationMail::class)->mailer()
                : app(SellerMailAccountService::class)->mailer($account,$internal || (!$account && $claimed->quote?->profile?->delivery_provider==='ses'));
            $sent=$mailer->to($claimed->recipients)->send(new \App\Mail\CommunicationMail($claimed));
            $claimed->refresh();
            if (!$sent) { $claimed->update(['status'=>'cancelled','error_code'=>'recipient_suppressed','leased_until'=>null]); return 'cancelled'; }
            $claimed->update(['status'=>'sent','sent_at'=>now(),'provider_message_id'=>$claimed->mailLog?->provider_message_id,
                'sender_email'=>$claimed->mailLog?->from_email,'leased_until'=>null]);
            app(CommunicationInbox::class)->replied($claimed);
            return 'sent';
        } catch (\Throwable $exception) {
            $claimed->refresh();
            $definite=$exception instanceof ValidationException || $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpException;
            $log=$claimed->mailLog;
            if ($log?->provider==='ses' && $log->status==='failed' && !$log->accepted_at && !$log->provider_message_id
                && in_array($log->error_code,['AccessDeniedException','AccessDenied'],true)) $definite=true;
            $claimed->update(['status'=>$definite?'failed':'uncertain','error_code'=>$definite?'delivery_rejected':'delivery_unconfirmed','leased_until'=>null]);
            \Log::warning('Comunicación pendiente de confirmar.', ['communication_id'=>$claimed->id,'error_type'=>get_class($exception)]);
            return $claimed->status;
        }
    }

    public function syncBrightbean(BrightbeanMessage $source): void
    {
        if (!$this->ready() || !array_key_exists($source->platform,config('communications.channels',[])) || $source->platform==='email' || $source->internal) return;
        $contact=$source->contact ?? []; $email=mb_strtolower(trim((string)($contact['email']??'')));
        $clients=filter_var($email,FILTER_VALIDATE_EMAIL) ? User::whereRaw('LOWER(TRIM(email)) = ?',[$email])->whereHas('roles',fn ($r)=>$r->where('name','Cliente'))->limit(2)->get() : collect();
        if ($clients->isEmpty() && filled($contact['phone']??null)) {
            $phone=preg_replace('/\D/','',(string)$contact['phone']);
            if (strlen($phone)>=8) $clients=User::select('id','phone')->where('phone','like','%'.substr($phone,-8).'%')->whereHas('roles',fn ($r)=>$r->where('name','Cliente'))->get()
                ->filter(fn ($u)=>preg_replace('/\D/','',(string)$u->phone)===$phone)->take(2);
        }
        $client=$clients->count()===1?$clients->first():null;
        $thread=CommunicationThread::firstOrCreate(['identity'=>hash('sha256','brightbean|'.$source->workspace_id.'|'.$source->conversation_id)], [
            'channel'=>$source->platform,'client_id'=>$client?->id,'contact_email'=>$email ?: null,
            'contact_name'=>trim(($contact['first_name']??'').' '.($contact['last_name']??'')),
            'workspace_id'=>$source->workspace_id,'conversation_id'=>$source->conversation_id,'contact_id'=>$source->contact_id,'connection_id'=>$source->connection_id]);
        // Existing links are deliberate and are not reassigned by a later name/phone change.
        $outbound=BrightbeanOutboundMessage::where('workspace_id',$source->workspace_id)->where('external_id',$source->external_id)->first();
        $row=$outbound ? CommunicationMessage::where('brightbean_outbound_id',$outbound->id)->first() : null;
        $row ??= CommunicationMessage::firstOrNew(['source_key'=>hash('sha256','brightbean|'.$source->workspace_id.'|'.$source->external_id)]);
        $row->fill(['thread_id'=>$thread->id,'direction'=>$source->direction,'status'=>$source->status,
            'body'=>$source->status==='deleted'?'':($source->text ?: '[Mensaje con contenido multimedia recibido en '.config('communications.channels.'.$source->platform,$source->platform).']'),
            'headers'=>$source->status==='deleted'?[]:array_merge($row->headers??[],['brightbean_body'=>$source->body]),'recipients'=>[], 'provider_message_id'=>$source->external_id,
            'received_at'=>$source->direction==='in'?$source->source_created_at:null,'sent_at'=>$source->direction==='out'?$source->source_created_at:null])->save();
        if ($row->direction==='out' && in_array($row->status,['sent','delivered','read'],true)) app(CommunicationInbox::class)->replied($row);
        if (!$thread->last_message_at || $source->source_created_at->gt($thread->last_message_at)) $thread->update(['last_message_at'=>$source->source_created_at]);
    }
}
