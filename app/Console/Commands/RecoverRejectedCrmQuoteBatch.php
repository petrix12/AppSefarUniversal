<?php

namespace App\Console\Commands;

use App\Models\CrmQuoteBatch;
use App\Services\CrmQuoteBatchRecovery;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class RecoverRejectedCrmQuoteBatch extends Command
{
    protected $signature='quotes:recover-rejected {--batch= : ID del lote} {--write : Programar únicamente los destinatarios recuperables}';
    protected $description='Revisa o recupera envíos rechazados por permisos SES sin repetir los ya aceptados';

    public function handle(CrmQuoteBatchRecovery $recovery): int
    {
        if (!$this->option('batch')) {
            if ($this->option('write')) { $this->error('Indique --batch=ID.'); return self::FAILURE; }
            $batches=CrmQuoteBatch::whereNotNull('confirmed_at')->latest()->limit(20)->get(['id','name','status']);
            $this->table(['Lote','Nombre','Estado'],$batches->map(fn ($b)=>[$b->id,$b->name,$b->status])->all());
            $this->info('Solo lectura. Revise un lote con --batch=ID; no se envió ni se programó ningún correo.');
            return self::SUCCESS;
        }
        if (!ctype_digit((string)$this->option('batch')) || !(int)$this->option('batch')) { $this->error('El ID del lote no es válido.'); return self::FAILURE; }
        $batch=CrmQuoteBatch::find((int)$this->option('batch'));
        if (!$batch) { $this->error('No se encontró el lote.'); return self::FAILURE; }
        try {
            if ($this->option('write')) {
                $queued=$recovery->queue($batch->id);
                $this->info('Destinatarios programados: '.$queued.'. El scheduler enviará el lote por SES.');
            } else {
                $report=$recovery->inspect($batch);
                $this->table(['Fila','Presupuesto','Recuperable','Motivo'],array_map(fn ($r)=>[
                    $r['row']->row_number,$r['row']->crm_quote_id ?: 'Por crear',$r['eligible']?'Sí':'No',$r['reason']],$report));
                $this->info('Solo lectura. Recuperables: '.count(array_filter($report,fn ($r)=>$r['eligible'])).'. Use --write después de corregir los permisos y realizar una prueba SES.');
            }
        } catch (ValidationException $exception) {
            $this->error(collect($exception->errors())->flatten()->first()); return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
