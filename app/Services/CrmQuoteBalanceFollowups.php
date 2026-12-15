<?php

namespace App\Services;

use App\Models\{CommunicationMessage, CrmQuote, CrmQuoteBalanceFollowup};
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB, Schema};

class CrmQuoteBalanceFollowups
{
    private const INTERVAL_DAYS = 30;

    /** Called while the quote is locked by the payment transaction. */
    public function paymentRecorded(CrmQuote $quote): void
    {
        // A rolling deployment can briefly run code before the migration; the migration backfills existing balances.
        if (!Schema::hasTable('crm_quote_balance_followups')) return;
        $followup = $quote->balanceFollowup()->lockForUpdate()->first();
        if ($followup?->status === 'processing') {
            CommunicationMessage::whereKey($followup->message_id)->where('status', 'held')->update(['status'=>'cancelled']);
        }
        if ($quote->status === 'paid' || $quote->balanceCents() === 0) {
            $followup?->update(['status'=>'stopped','stop_reason'=>'paid','due_at'=>null]);
            return;
        }
        if ($followup && ($followup->status === 'review'
            || ($followup->status === 'stopped' && $followup->stop_reason !== 'paid'))) return;
        $lastPayment = $quote->paymentOrders()->where('status','paid')->max('paid_at');
        if (!$lastPayment) return;
        $base = Carbon::parse($lastPayment);
        if ($followup?->last_sent_at && $followup->last_sent_at->gt($base)) $base = $followup->last_sent_at->copy();
        $attributes = ['status'=>'scheduled','due_at'=>$base->addDays(self::INTERVAL_DAYS),'stop_reason'=>null,'message_id'=>null,
            'generation'=>(int)($followup?->generation ?? 0)+1];
        $followup ? $followup->update($attributes) : $quote->balanceFollowup()->create($attributes);
    }

    public function stop(CrmQuote $quote): void
    {
        DB::transaction(function () use ($quote) {
            $quote = CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $followup = $quote->balanceFollowup()->lockForUpdate()->first();
            if (!$followup) return;
            if ($followup->status === 'processing') {
                CommunicationMessage::whereKey($followup->message_id)->where('status','held')->update(['status'=>'cancelled']);
            }
            $followup->update(['status'=>'stopped','stop_reason'=>'manual','due_at'=>null]);
        });
    }

    private function ineligible(CrmQuote $quote): ?string
    {
        if ($quote->status !== 'partially_paid' || $quote->balanceCents() <= 0) return 'paid';
        $delivery = $quote->latestSentDelivery;
        if (!$delivery || !$quote->profile || (int)$delivery->revision !== (int)$quote->profile->revision) return 'delivery_missing';
        $email = mb_strtolower(trim($quote->client?->email ?: $quote->lead?->email ?: ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $email !== mb_strtolower(trim($delivery->recipient_email))) return 'contact_changed';
        if (app(EmailDeliveryPolicy::class)->blocked($email)) return 'email_blocked';
        if ($quote->client && app(ClientRestrictionService::class)->isRestricted($quote->client)) return 'client_blocked';
        try { app(ClientRestrictionService::class)->assertEmailDeliverable($email); } catch (\Throwable) { return 'client_blocked'; }
        if (in_array($quote->profile->response_kind, ['unsubscribed','rejected'], true)) return 'opt_out';
        $thread = app(CommunicationService::class)->emailThread($quote->client, $quote->lead, $email);
        if ($thread->messages()->where('direction','in')->where('status','!=','deleted')
            ->whereIn('classification',['unsubscribe','negative'])->exists()) return 'opt_out';
        if ($thread->messages()->where('direction','in')->where('status','received')->whereNull('handled_at')
            ->where(fn ($query)=>$query->whereNull('classification')->orWhere('classification','unknown'))->exists()) return 'response_pending';
        return null;
    }

    public function process(CrmQuoteBalanceFollowup $followup): string
    {
        $claim = DB::transaction(function () use ($followup) {
            $quote = CrmQuote::whereKey($followup->crm_quote_id)->lockForUpdate()->first();
            if (!$quote) return null;
            $row = CrmQuoteBalanceFollowup::whereKey($followup->id)->lockForUpdate()->firstOrFail();
            if ($row->status === 'processing' && $row->updated_at->lt(now()->subMinutes(10))) {
                $row->update(['status'=>'review','stop_reason'=>'delivery_unconfirmed']);
                return null;
            }
            if ($row->status !== 'scheduled' || !$row->due_at || $row->due_at->isFuture()) return null;
            if ($reason = $this->ineligible($quote)) {
                if ($reason === 'response_pending') { $row->update(['stop_reason'=>$reason]); return null; }
                $row->update(['status'=>'stopped','stop_reason'=>$reason,'due_at'=>null]); return null;
            }
            $delivery = $quote->latestSentDelivery;
            $thread = app(CommunicationService::class)->emailThread($quote->client,$quote->lead,$delivery->recipient_email,$delivery->snapshot['recipient']);
            $balance = format_money($quote->balanceCents()/100,2,',','.').' '.$quote->currency;
            $body = 'Respetado/a '.$delivery->snapshot['recipient'].','."\n\n".
                'Su presupuesto '.$quote->quote_number.' tiene un saldo pendiente de '.$balance.'. Puede consultar su propuesta y realizar otro abono desde la aplicación.'."\n\n".
                'Si ya realizó un pago por otro medio, por favor avise a nuestro equipo para que podamos registrarlo.'."\n\n".
                'Si no desea recibir estos recordatorios, responda a este correo indicándolo.'."\n\n".
                'Atentamente, equipo de Sefar Universal.';
            $message = app(CommunicationService::class)->enqueue($thread, [
                'kind'=>'balance_reminder','status'=>'held','quote_id'=>$quote->id,'quote_delivery_id'=>$delivery->id,
                'subject'=>'Recordatorio de saldo pendiente · '.$quote->quote_number,'body'=>$body,
                'recipients'=>[$delivery->recipient_email], 'sender_account_id'=>app(SellerMailAccountService::class)->forQuote($quote)?->id,
            ], 'balance-reminder:'.$quote->id.':'.$row->generation.':'.$row->due_at->copy()->utc()->toIso8601String());
            $row->update(['status'=>'processing','message_id'=>$message->id,'stop_reason'=>null]);
            return ['quote_id'=>$quote->id,'followup_id'=>$row->id,'message_id'=>$message->id];
        });
        if (!$claim) return 'skipped';

        try {
            // Keep the quote locked through the provider call: a concurrent payment cannot change the stated balance.
            return DB::transaction(function () use ($claim) {
                $quote = CrmQuote::whereKey($claim['quote_id'])->lockForUpdate()->firstOrFail();
                $row = CrmQuoteBalanceFollowup::whereKey($claim['followup_id'])->lockForUpdate()->firstOrFail();
                $message = CommunicationMessage::whereKey($claim['message_id'])->lockForUpdate()->firstOrFail();
                if ($row->status !== 'processing' || (int)$row->message_id !== (int)$message->id || $message->status !== 'held') return 'skipped';
                if ($reason = $this->ineligible($quote)) {
                    $message->update(['status'=>'cancelled']);
                    if ($reason === 'response_pending') {
                        $row->update(['status'=>'scheduled','message_id'=>null,'generation'=>$row->generation+1,'stop_reason'=>$reason]);
                    } else $row->update(['status'=>'stopped','stop_reason'=>$reason,'due_at'=>null]);
                    return 'skipped';
                }
                $message->update(['status'=>'pending']);
                $result = app(CommunicationService::class)->send($message);
                if ($result !== 'sent') {
                    $row->update(['status'=>'review','stop_reason'=>'delivery_unconfirmed']); return 'review';
                }
                $row->update(['status'=>'scheduled','last_sent_at'=>now(),'due_at'=>now()->addDays(self::INTERVAL_DAYS),
                    'message_id'=>null,'stop_reason'=>null]);
                return 'sent';
            });
        } catch (\Throwable $exception) {
            // The provider may have accepted the message. Never retry an ambiguous send automatically.
            CrmQuoteBalanceFollowup::whereKey($claim['followup_id'])->where('status','processing')
                ->where('message_id',$claim['message_id'])->update(['status'=>'review','stop_reason'=>'delivery_unconfirmed']);
            \Log::warning('Recordatorio de saldo pendiente de revisión.',['followup_id'=>$claim['followup_id'],'error_type'=>get_class($exception)]);
            return 'review';
        }
    }
}
