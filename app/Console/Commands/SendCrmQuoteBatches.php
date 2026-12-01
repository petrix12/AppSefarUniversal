<?php

namespace App\Console\Commands;

use App\Models\CrmQuoteBatchRecipient;
use App\Services\{AppMailSettings, CrmQuoteBatchService};
use Illuminate\Console\Command;

class SendCrmQuoteBatches extends Command
{
    protected $signature='quotes:send-batches {--limit= : Máximo de envíos en esta ejecución}';
    protected $description='Procesa los lotes de presupuestos confirmados usando Amazon SES';

    public function handle(CrmQuoteBatchService $service,AppMailSettings $settings): int
    {
        if (!$settings->sesReady()) { $this->warn('Amazon SES de correo de la app necesita configuración. No se enviaron presupuestos.'); return self::SUCCESS; }
        $limit=max(1,min(100,(int)($this->option('limit') ?: config('crm_quotes.batch_per_run',20))));
        // A terminated process cannot prove whether its provider accepted a message.
        $interrupted=CrmQuoteBatchRecipient::where('status','processing')->where('updated_at','<',now()->subMinutes(10))->pluck('batch_id')->unique();
        CrmQuoteBatchRecipient::where('status','processing')->where('updated_at','<',now()->subMinutes(10))
            ->update(['status'=>'uncertain','reason'=>'Proceso interrumpido. Revise el envío antes de repetirlo.']);
        foreach ($interrupted as $batchId) $service->finish($batchId);
        $rows=CrmQuoteBatchRecipient::where('status','pending')->whereHas('batch',fn ($q)=>$q->where('status','sending'))->orderBy('id')->limit($limit)->get();
        $processed=0;
        foreach ($rows as $row) {
            try { $service->process($row); $processed++; }
            catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('Destinatario de lote pendiente de preparación.', ['recipient_id'=>$row->id,
                    'error_type'=>get_class($exception),'file'=>basename($exception->getFile()),'line'=>$exception->getLine()]);
                $this->warn('No se pudo preparar un destinatario; permanece pendiente.');
            }
        }
        $this->info("Destinatarios procesados: {$processed}.");
        return self::SUCCESS;
    }
}
