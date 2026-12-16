<?php
namespace App\Services;

use App\Mail\CrmQuoteMail;
use App\Models\{CrmQuote, CrmQuoteDelivery, CrmQuoteProfile};
use Illuminate\Support\Facades\{DB, Mail};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CrmQuoteDeliveryService
{
    public function send(CrmQuote $quote, bool $followup = false, bool $activity = false): bool
    {
        app(CrmQuoteTemplates::class)->profile($quote);
        $delivery = DB::transaction(function () use ($quote, $followup, $activity) {
            $row = CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $profile = $row->profile()->lockForUpdate()->firstOrFail();
            if (in_array($row->status, ['paid','partially_paid','rejected','accepted','expired'], true)) return null;
            $firstDelivery = !$followup && !$row->deliveries()->where('revision',$profile->revision)->where('kind','initial')->where('status','sent')->exists();
            if ($firstDelivery && CrmQuoteSefardiOffer::applies($profile->content)) {
                $today=now('America/Caracas');
                if ($today->toDateString()>CrmQuoteSefardiOffer::LAST_DAY) {
                    throw ValidationException::withMessages(['send'=>'La oferta de 2026 venció. Seleccione el diseño sefardí sin oferta y actualice los textos y honorarios antes de enviar un presupuesto para 2027.']);
                }
                if ($row->currency!=='EUR' || \App\Support\QuoteMoney::cents($row->subtotal)!==831100) {
                    throw ValidationException::withMessages(['send'=>'La oferta de 2026 requiere honorarios de 8.311 EUR. Revise el presupuesto antes de enviarlo.']);
                }
                $validUntil=min($today->copy()->addDays(7)->toDateString(), CrmQuoteSefardiOffer::LAST_DAY);
                if ($row->valid_until) $validUntil=min($validUntil,$row->valid_until->toDateString());
                $row->update(['valid_until'=>$validUntil]);
            } elseif ($firstDelivery && !empty($profile->content['validity_from_send'])) {
                $row->update(['valid_until'=>now('America/Caracas')->addDays((int)$profile->content['validity_days'])->toDateString()]);
            }
            if ($row->isExpired()) return null;
            if (!$row->servicio_id) throw ValidationException::withMessages(['send' => 'Selecciona el servicio antes de enviar.']);
            $sellerAccount=app(SellerMailAccountService::class)->forQuote($row);
            if (!$sellerAccount && $profile->delivery_provider === 'ses' && !app(AppMailSettings::class)->sesReady()) {
                throw ValidationException::withMessages(['send'=>'Configure Amazon SES de correo de la app antes de enviar este presupuesto.']);
            }
            if ($row->deliveries()->whereIn('status', ['reserved','uncertain'])->exists()) return null;
            if ($followup && !$this->eligible($row, $profile, $activity)) return null;
            if (!$followup && $row->deliveries()->where('kind','initial')->where('revision',$profile->revision)->where('status','sent')->exists()) {
                throw ValidationException::withMessages(['send' => 'Esta versión ya fue enviada. Edita el presupuesto para preparar una nueva versión.']);
            }
            $snapshot = app(CrmQuoteTemplates::class)->snapshot($row);
            $latest = $row->deliveries()->where('status','sent')->first();
            if ($followup && $latest && $latest->recipient_email !== $snapshot['recipient_email']) {
                $this->stop($profile, 'contact_changed'); return null;
            }
            if (!filter_var($snapshot['recipient_email'], FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['send' => 'El representado necesita un correo válido para recibir el presupuesto.']);
            }
            if (app(CrmQuoteEmailPreferences::class)->blocked($snapshot['recipient_email'])) {
                throw ValidationException::withMessages(['send'=>'Esta dirección solicitó no recibir correos de presupuestos.']);
            }
            app(EmailDeliveryPolicy::class)->assertDeliverable($snapshot['recipient_email']);
            app(ClientRestrictionService::class)->assertEmailDeliverable($snapshot['recipient_email']);
            if ($row->client) app(ClientRestrictionService::class)->assertDeliverable($row->client);
            $token = bin2hex(random_bytes(32));
            $automationFields=\Illuminate\Support\Facades\Schema::hasColumn('crm_quote_deliveries','trigger')
                ? ['trigger'=>$activity?'activity':($followup?'scheduled':'initial'),'sender_account_id'=>$sellerAccount?->id] : [];
            return $row->deliveries()->create($automationFields+['revision' => $profile->revision, 'kind' => $followup ? 'followup' : 'initial',
                'sequence' => $followup ? $profile->followup_count + 1 : 0, 'reservation_key' => (string) Str::uuid(),
                'token_hash' => hash('sha256', $token), 'token' => $token, 'snapshot' => $snapshot, 'recipient_email' => $snapshot['recipient_email']]);
        });
        if (!$delivery) return false;
        try {
            if ($followup && \Illuminate\Support\Facades\Schema::hasColumn('crm_quote_deliveries','message_body')) {
                $delivery->update(['message_body'=>app(CrmQuoteCommunicationAi::class)->summary($delivery->snapshot)]);
            }
            $mailer = Mail::getFacadeRoot();
            if ($delivery->sender_account_id) {
                $mailer=app(SellerMailAccountService::class)->mailer(\App\Models\CommunicationMailAccount::findOrFail($delivery->sender_account_id));
            } elseif ($delivery->quote->profile->delivery_provider === 'ses') {
                $mailer=app(\Illuminate\Mail\MailManager::class)->build(['transport'=>'app-mail','provider_override'=>'ses']);
                $ses=app(AppMailSettings::class)->ses();
                $mailer->alwaysFrom($ses['from_email'],$ses['from_name']??'Sefar Universal');
            }
            $sent = $mailer->to($delivery->recipient_email)->send(new CrmQuoteMail($delivery));
        } catch (\Throwable $exception) {
            $delivery->refresh();
            $denied=app(CrmQuoteSesFailure::class)->permissionDenied($delivery);
            $code=$denied?'ses_access_denied':'delivery_unconfirmed';
            \Illuminate\Support\Facades\Log::warning('Envío de presupuesto sin confirmar.', ['delivery_id'=>$delivery->id,
                'error_code'=>$code,'error_type'=>get_class($exception),'file'=>basename($exception->getFile()),'line'=>$exception->getLine()]);
            // A provider timeout can hide an accepted send. Do not automatically duplicate it.
            $delivery->update(['status'=>$denied?'failed':'uncertain','error_code'=>$code]);
            CrmQuoteProfile::where('crm_quote_id',$quote->id)->update(['stopped_at'=>now(),'stop_reason'=>$code,'next_followup_at'=>null]);
            return false;
        }
        if (!$sent) { $delivery->update(['status'=>'skipped']); return false; }
        DB::transaction(function () use ($quote, $delivery, $followup) {
            $row = CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $profile = $row->profile()->lockForUpdate()->firstOrFail();
            $delivery->update(['status'=>'sent','sent_at'=>now()]);
            if ($followup) $profile->followup_count++;
            if (!$followup && $profile->stop_reason==='ses_access_denied' && !$profile->responded_at) {
                $profile->stopped_at=null; $profile->stop_reason=null;
            }
            $profile->first_sent_at ??= now(); $profile->last_sent_at = now();
            if ($profile->followup_count >= config('crm_quotes.max_followups',3)) $this->stop($profile,'limit_reached');
            elseif (!$profile->stopped_at && $profile->followups_enabled && !in_array($row->status,['paid','accepted','rejected','expired'],true))
                $profile->next_followup_at = now()->addDays(config('crm_quotes.followup_days',15));
            $profile->save();
            if ($row->status === 'draft') $row->update(['status'=>'sent']);
        });
        try { app(CrmQuoteAutomationService::class)->sent($delivery->fresh()); } catch (\Throwable $exception) {
            \Log::warning('Aviso del presupuesto pendiente de registrar.',['delivery_id'=>$delivery->id,'error_type'=>get_class($exception)]);
        }
        return true;
    }

    public function eligible(CrmQuote $quote, ?CrmQuoteProfile $profile = null, bool $activity = false): bool
    {
        $profile ??= $quote->profile;
        if (!$profile || $quote->status !== 'sent' || $quote->isExpired() || !$profile->followups_enabled || $profile->stopped_at
            || $profile->responded_at || (!$activity && (!$profile->next_followup_at || $profile->next_followup_at->isFuture()))
            || ($activity && $profile->followup_count>0) || $profile->followup_count >= config('crm_quotes.max_followups',3)) return false;
        // Newly edited terms must be explicitly sent before automatic follow-up resumes.
        if (!$quote->deliveries()->where('status','sent')->where('revision',$profile->revision)->exists()) return false;
        $email = $quote->client?->email ?: $quote->lead?->email ?: '';
        if (app(EmailDeliveryPolicy::class)->blocked($email) || app(CrmQuoteEmailPreferences::class)->blocked($email)
            || ($quote->client && app(ClientRestrictionService::class)->isRestricted($quote->client))) return false;
        if ($quote->lead && $quote->lead->estado !== 'abierto') return false;
        return !$quote->deliveries()->whereIn('status',['reserved','uncertain'])->exists();
    }

    public function stop(CrmQuoteProfile $profile, string $reason): void
    {
        $profile->forceFill(['stopped_at'=>now(),'stop_reason'=>$reason,'next_followup_at'=>null])->save();
    }

    public function response(CrmQuote $quote, string $kind, ?string $message, ?int $revision = null, bool $recordCommunication = true, ?string $communicationKey = null): void
    {
        DB::transaction(function () use ($quote,$kind,$message,$revision) {
            $row = CrmQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $profile = app(CrmQuoteTemplates::class)->profile($row);
            abort_if($revision !== null && $revision !== $profile->revision,409,'Solicite la versión vigente del presupuesto.');
            $profile->update(['response_kind'=>$kind,'response_message'=>$message,'responded_at'=>now()]);
            if (in_array($row->status,['paid','partially_paid'],true)) return;
            $this->stop($profile,$kind);
            if (in_array($kind,['accepted','rejected'],true)) $row->update(['status'=>$kind]);
        });
        if ($kind==='unsubscribed' && $quote->latestSentDelivery) {
            app(CrmQuoteEmailPreferences::class)->block($quote->latestSentDelivery->recipient_email);
        }
        if ($recordCommunication) app(CrmQuoteAutomationService::class)->formResponse($quote,$kind,$message,$communicationKey);
    }
}
