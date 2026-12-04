<?php

namespace App\Services;

use App\Models\CrmQuoteBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CrmQuoteBatchRecovery
{
    public function __construct(private CrmQuoteSesFailure $failure) {}

    public function inspect(CrmQuoteBatch $batch,bool $lock=false): array
    {
        if (!$batch->confirmed_at) throw ValidationException::withMessages(['batch'=>'El lote todavía no fue confirmado. Use la revisión habitual de destinatarios.']);
        if ($batch->recipients()->where('status','processing')->exists()) throw ValidationException::withMessages(['batch'=>'Hay un envío en curso. Espere a que finalice antes de recuperar el lote.']);
        $query=$batch->recipients()->where('selected',true)->whereIn('status',['pending','cancelled','failed','uncertain'])->orderBy('id');
        if ($lock) $query->lockForUpdate();
        $query->with(['quote'=>function ($q) use ($lock) {
            $q->select('id','servicio_id','status','valid_until');
            if ($lock) $q->lockForUpdate();
        },'quote.profile','quote.paymentOrders:id,crm_quote_id',
            'quote.deliveries'=>fn ($q)=>$q->select('id','crm_quote_id','revision','kind','status','error_code','app_mail_log_id')->with('mailLog')]);
        return $query->get()->map(function ($row) use ($batch) {
            $quote=$row->quote; $eligible=false; $reason='Requiere revisión manual.'; $rejected=collect();
            if (!$row->crm_quote_id) {
                $eligible=in_array($row->status,['pending','cancelled'],true);
                $reason=$eligible?'Destinatario que todavía no se intentó enviar.':'No hay un presupuesto vinculado.';
            } elseif (!$quote) $reason='El presupuesto está archivado o no está disponible.';
            elseif (!$quote->profile || $quote->paymentOrders->isNotEmpty() || !in_array($quote->status,['draft','sent'],true)
                || $quote->profile->responded_at || (int)$quote->servicio_id!==(int)$batch->servicio_id) $reason='El presupuesto cambió, recibió una respuesta o tiene un pago iniciado.';
            elseif ($quote->isExpired() && empty($quote->profile->content['validity_from_send'])) $reason='El presupuesto está vencido.';
            elseif ($quote->profile->stopped_at && !in_array($quote->profile->stop_reason,['delivery_unconfirmed','ses_access_denied'],true)) $reason='El seguimiento fue detenido por otro motivo.';
            elseif ($quote->deliveries->contains(fn ($d)=>$d->status==='sent' && $d->revision===$quote->profile->revision)) $reason='Esta versión ya fue enviada; no se repetirá.';
            else {
                $open=$quote->deliveries->filter(fn ($d)=>in_array($d->status,['reserved','uncertain','failed'],true));
                $rejected=$open->filter(fn ($d)=>$d->kind==='initial' && $d->revision===$quote->profile->revision && $this->failure->permissionDenied($d));
                $eligible=$open->isNotEmpty() && $rejected->count()===$open->count();
                $reason=$eligible?'Amazon SES rechazó el envío por permisos, sin aceptación.':'Hay intentos cuyo resultado no se puede confirmar.';
            }
            return compact('row','eligible','reason','rejected');
        })->all();
    }

    public function queue(int $batchId): int
    {
        $settings=app(AppMailSettings::class);
        if (!$settings->sesReady() || !$settings->tested()) throw ValidationException::withMessages([
            'ses'=>'Envíe primero una prueba SES desde Integraciones → Correo de la app con la configuración actual.']);
        return DB::transaction(function () use ($batchId) {
            $batch=CrmQuoteBatch::whereKey($batchId)->lockForUpdate()->firstOrFail();
            if (!$batch->servicio_id || (!empty($batch->prototype['valid_until']) && $batch->prototype['valid_until']<now('America/Caracas')->toDateString())) {
                throw ValidationException::withMessages(['batch'=>'Revise el servicio o la vigencia del lote antes de recuperarlo.']);
            }
            $queued=0;
            foreach ($this->inspect($batch,true) as $candidate) {
                if (!$candidate['eligible']) continue;
                foreach ($candidate['rejected'] as $delivery) $delivery->update(['status'=>'failed','error_code'=>'ses_access_denied']);
                $row=$candidate['row'];
                if ($row->quote) $row->quote->profile->update(['stopped_at'=>null,'stop_reason'=>null,'next_followup_at'=>null]);
                $row->update(['status'=>'pending','reason'=>null,'sent_at'=>null]);
                $queued++;
            }
            if ($queued) $batch->update(['status'=>'sending','cancelled_at'=>null,'completed_at'=>null]);
            return $queued;
        },3);
    }
}
