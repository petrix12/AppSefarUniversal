<?php

namespace App\Services;

use App\Models\{CrmQuote, CrmQuoteBatch, CrmQuoteBatchRecipient, Lead, User};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CrmQuoteBatchService
{
    public function contact(string $email): ?User
    {
        app(EmailDeliveryPolicy::class)->assertDeliverable($email);
        app(ClientRestrictionService::class)->assertEmailDeliverable($email);
        $users=User::whereRaw('LOWER(TRIM(email)) = ?',[$email])->get();
        abort_if($users->count()>1 || ($users->first() && !$users->first()->hasRole('Cliente')),422,'Cuenta no disponible para este envío.');
        return $users->first();
    }

    public function prepare(CrmQuoteBatch $batch,array $records): void
    {
        $emails=array_values(array_unique(array_column(array_filter($records,fn ($r)=>$r['valid']),'email')));
        $blocked=[];
        if (Schema::hasTable('email_suppressions')) {
            $blocked=array_fill_keys(\App\Models\EmailSuppression::whereIn('email',$emails)->whereNull('cleared_at')->pluck('email')->all(),true);
        }
        $users=User::select('id','email')->with('roles:id,name')->whereIn(DB::raw('LOWER(TRIM(email))'),$emails)->get()
            ->groupBy(fn ($u)=>mb_strtolower(trim($u->email)));
        if (Schema::hasTable('user_access_blocks')) {
            $secondary=Schema::hasColumn('users','email_2');
            $restricted=User::whereHas('accessBlock')->where(function ($q) use ($emails,$secondary) {
                $q->whereIn(DB::raw('LOWER(TRIM(email))'),$emails);
                if ($secondary) $q->orWhereIn(DB::raw('LOWER(TRIM(email_2))'),$emails);
            })->get($secondary?['id','email','email_2']:['id','email']);
            foreach ($restricted as $user) foreach ([$user->email,$user->email_2] as $address) if ($address) $blocked[mb_strtolower(trim($address))]=true;
        }
        $seen=[]; $rows=[];
        foreach ($records as $record) {
            $status='eligible'; $reason=null;
            if (!$record['valid']) { $status='invalid'; $reason='Revise el formato del correo.'; }
            elseif (isset($seen[$record['email']])) { $status='duplicate'; $reason='Este correo ya aparece en la lista.'; }
            else {
                $seen[$record['email']]=true;
                $matches=$users->get($record['email'],collect());
                if (isset($blocked[$record['email']]) || $matches->count()>1 || ($matches->first() && !$matches->first()->hasRole('Cliente'))) {
                    $status='blocked'; $reason='Dirección suprimida o cuenta no disponible para envíos.';
                }
            }
            unset($record['valid']); $rows[]=$record+['status'=>$status,'reason'=>$reason];
        }
        foreach (array_chunk($rows,100) as $chunk) $batch->recipients()->createMany($chunk);
    }

    public function select(CrmQuoteBatch $batch,array $selection): int
    {
        return DB::transaction(function () use ($batch,$selection) {
            $batch=CrmQuoteBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            abort_unless($batch->status==='draft',409,'La lista ya está confirmada.');
            $this->applySelection($batch,$selection);
            return $batch->recipients()->where('status','eligible')->where('selected',true)->count();
        });
    }

    private function applySelection(CrmQuoteBatch $batch,array $selection): void
    {
        $mode=$selection['mode']??'page';
        $query=$batch->recipients()->where('status','eligible');
        if (in_array($mode,['all','none'],true)) { $query->update(['selected'=>$mode==='all']); return; }
        $page=array_map('intval',$selection['page_ids']??[]);
        $chosen=array_map('intval',$selection['recipient_ids']??[]);
        if (array_diff($chosen,$page) || $batch->recipients()->where('status','eligible')->whereIn('id',$page)->count()!==count($page)) {
            throw ValidationException::withMessages(['selection'=>'La selección no corresponde a los destinatarios aptos de este lote.']);
        }
        $batch->recipients()->where('status','eligible')->whereIn('id',$page)->update(['selected'=>false]);
        $batch->recipients()->where('status','eligible')->whereIn('id',$chosen)->update(['selected'=>true]);
    }

    public function confirm(CrmQuoteBatch $batch,?array $selection=null): void
    {
        if (!app(AppMailSettings::class)->sesReady()) throw ValidationException::withMessages(['batch'=>'Configure Amazon SES de correo de la app antes de enviar el lote.']);
        DB::transaction(function () use ($batch,$selection) {
            $batch=CrmQuoteBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($batch->status==='sending' || str_starts_with($batch->status,'completed')) return;
            abort_unless($batch->status==='draft',409);
            if ($selection!==null) $this->applySelection($batch,$selection);
            if (!$batch->servicio_id || (!empty($batch->prototype['valid_until']) && $batch->prototype['valid_until']<now('America/Caracas')->format('Y-m-d')))
                throw ValidationException::withMessages(['batch'=>'Revise el servicio y la vigencia antes de enviar.']);
            if (!$batch->recipients()->where('status','eligible')->where('selected',true)->exists()) throw ValidationException::withMessages(['batch'=>'Seleccione al menos un destinatario apto para enviar.']);
            $batch->recipients()->where('status','eligible')->where('selected',true)->update(['status'=>'pending']);
            $batch->recipients()->where('status','eligible')->where('selected',false)->update(['status'=>'not_selected','reason'=>'No seleccionado para este envío.']);
            $batch->update(['status'=>'sending','confirmed_at'=>now()]);
        });
    }

    public function cancel(CrmQuoteBatch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $batch=CrmQuoteBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if (str_starts_with($batch->status,'completed') || $batch->status==='cancelled') return;
            $batch->update(['status'=>'cancelled','cancelled_at'=>now()]);
            $batch->recipients()->whereIn('status',['eligible','pending'])->update(['status'=>'cancelled']);
        });
    }

    public function process(CrmQuoteBatchRecipient $recipient): void
    {
        $row=DB::transaction(function () use ($recipient) {
            $batch=CrmQuoteBatch::whereKey($recipient->batch_id)->lockForUpdate()->firstOrFail();
            $row=CrmQuoteBatchRecipient::whereKey($recipient->id)->lockForUpdate()->firstOrFail();
            if ($batch->status!=='sending' || $row->status!=='pending') return null;
            if (!$batch->servicio_id || (!empty($batch->prototype['valid_until']) && $batch->prototype['valid_until']<now('America/Caracas')->format('Y-m-d'))) {
                $row->update(['status'=>'skipped','reason'=>'Servicio eliminado o presupuesto vencido.']); return null;
            }
            try { $user=$this->contact($row->email); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                $row->update(['status'=>'skipped','reason'=>'Dirección suprimida o cuenta no disponible.']); return null;
            }
            if ($row->crm_quote_id) {
                $quote=$row->quote()->lockForUpdate()->first();
                if (!$quote || !$quote->profile || !in_array($quote->status,['draft','sent'],true) || $quote->paymentOrders()->exists()
                    || (int)$quote->servicio_id!==(int)$batch->servicio_id || $quote->profile->responded_at || $quote->profile->stopped_at) {
                    $row->update(['status'=>'skipped','reason'=>'El presupuesto existente cambió o tiene pagos; requiere revisión.']); return null;
                }
                $row->update(['status'=>'processing']);
                return $row;
            }
            $lead=$user?null:Lead::whereRaw('LOWER(email) = ?',[$row->email])->where('estado',Lead::STATUS_OPEN)->first();
            if (!$user && !$lead) $lead=Lead::create(['nombre'=>$row->name ?: 'Representado','email'=>$row->email,'origen'=>'Presupuestos · lista importada']);
            $p=$batch->prototype;
            $quote=CrmQuote::create(['quote_number'=>'TMP-'.Str::random(24),'client_id'=>$user?->id,'lead_id'=>$lead?->id,
                'created_by_user_id'=>$batch->created_by,'servicio_id'=>$batch->servicio_id,'title'=>$p['title'],'currency'=>$p['currency'],
                'subtotal'=>$p['subtotal'],'tax_amount'=>$p['tax_amount'],'total'=>$p['total'],'valid_until'=>$p['valid_until'],'status'=>'draft']);
            $quote->update(['quote_number'=>sprintf('COT-%s-%06d',now()->format('Y'),$quote->id)]);
            $quote->items()->create(['description'=>$p['content']['item_description'],'quantity'=>1,'unit_price'=>$p['subtotal'],'amount'=>$p['subtotal'],'position'=>0]);
            $quote->profile()->create(['template_id'=>$p['template_id'],'content'=>$p['content'],'followups_enabled'=>$p['followups_enabled'],'delivery_provider'=>'ses']);
            $row->update(['status'=>'processing','crm_quote_id'=>$quote->id]);
            return $row;
        });
        if ($row) {
            try {
                $sent=app(CrmQuoteDeliveryService::class)->send($row->quote);
                $last=$row->quote->deliveries()->first();
                $denied=$last && app(CrmQuoteSesFailure::class)->permissionDenied($last);
                $row->update(['status'=>$sent?'sent':($denied?'failed':'uncertain'),'sent_at'=>$sent?now():null,
                    'reason'=>$sent?null:($denied?app(CrmQuoteSesFailure::class)->description($last):'Compruebe el historial antes de repetir este envío.')]);
            } catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('Preparación de presupuesto de lote fallida.', ['recipient_id'=>$row->id,
                    'error_type'=>get_class($exception),'file'=>basename($exception->getFile()),'line'=>$exception->getLine()]);
                $row->update(['status'=>'failed','reason'=>'No se pudo preparar el envío. Revise el presupuesto individual.']);
            }
        }
        $this->finish($recipient->batch_id);
    }

    public function finish(int $batchId): void
    {
        DB::transaction(function () use ($batchId) {
            $batch=CrmQuoteBatch::whereKey($batchId)->lockForUpdate()->firstOrFail();
            if ($batch->status!=='sending' || $batch->recipients()->whereIn('status',['pending','processing'])->exists()) return;
            $issues=$batch->recipients()->whereIn('status',['failed','uncertain','skipped'])->exists();
            $batch->update(['status'=>$issues?'completed_with_issues':'completed','completed_at'=>now()]);
        });
    }
}
