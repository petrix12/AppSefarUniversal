<?php

namespace App\Services;

use App\Models\{CommunicationMessage, CrmQuoteBalanceFollowup, CrmQuoteDelivery, CrmQuoteEmailOptOut, CrmQuoteProfile};
use Illuminate\Support\Facades\{DB, Schema};

class CrmQuoteEmailPreferences
{
    public function blocked(string $address): bool
    {
        $email=mb_strtolower(trim($address));
        return $email!=='' && Schema::hasTable('crm_quote_email_opt_outs')
            && CrmQuoteEmailOptOut::where('email',$email)->exists();
    }

    public function unsubscribe(CrmQuoteDelivery $delivery): void
    {
        abort_unless(Schema::hasTable('crm_quote_email_opt_outs'),503,'El servicio de preferencias todavía no está disponible.');
        $email=mb_strtolower(trim($delivery->recipient_email));
        abort_unless(filter_var($email,FILTER_VALIDATE_EMAIL),422);
        DB::transaction(function () use ($delivery,$email) {
            $this->block($email);
            $quote=$delivery->quote;
            if (!$quote || !Schema::hasTable('communication_messages')) return;
            $thread=app(CommunicationService::class)->emailThread($quote->client,$quote->lead,$email,$delivery->snapshot['recipient']??null);
            CommunicationMessage::firstOrCreate(['source_key'=>hash('sha256','quote-email-opt-out:'.$delivery->id)], [
                'thread_id'=>$thread->id,'direction'=>'in','kind'=>'quote_response','status'=>'received','quote_id'=>$quote->id,
                'quote_delivery_id'=>$delivery->id,'sender_email'=>$email,'body'=>'Solicitó dejar de recibir correos de presupuestos.',
                'recipients'=>[],'classification'=>'unsubscribe','confidence'=>100,'received_at'=>now(),
            ]);
            $thread->update(['last_message_at'=>now()]);
        });
    }

    public function block(string $address): void
    {
        $email=mb_strtolower(trim($address));
        // Older application instances can still record responses while the migration is pending.
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || !Schema::hasTable('crm_quote_email_opt_outs')) return;
        DB::transaction(function () use ($email) {
            CrmQuoteEmailOptOut::firstOrCreate(['email'=>$email],['opted_out_at'=>now()]);
            $quoteIds=CrmQuoteDelivery::query()->whereRaw('LOWER(TRIM(recipient_email)) = ?',[$email])->select('crm_quote_id');
            CrmQuoteProfile::whereIn('crm_quote_id',$quoteIds)->update(['stopped_at'=>now(),'stop_reason'=>'unsubscribed','next_followup_at'=>null]);
            if (Schema::hasTable('crm_quote_balance_followups')) {
                CrmQuoteBalanceFollowup::whereIn('crm_quote_id',$quoteIds)->whereIn('status',['scheduled','processing'])
                    ->update(['status'=>'stopped','stop_reason'=>'opt_out','due_at'=>null]);
            }
        });
    }
}
