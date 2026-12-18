<?php
namespace App\Console\Commands;
use App\Models\{CommunicationMessage,CrmQuoteAutomationTask};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
class ProcessCommunications extends Command
{
    protected $signature='communications:process {--limit=20} {--sync-mailbox : Importar respuestas IMAP antes de procesar}';
    protected $description='Sincroniza respuestas y completa las comunicaciones y automatizaciones pendientes';
    public function handle(): int
    {
        if (!Schema::hasTable('communication_messages')) { $this->warn('Aplica la migración de comunicaciones.'); return self::SUCCESS; }
        if ($this->option('sync-mailbox')) {
            try { $count=app(\App\Services\CommunicationMailbox::class)->sync(); $this->line('Respuestas importadas: '.$count); }
            catch (\Throwable $e) {
                \App\Models\Setting::set('communications.imap_last_error_at',now()->toIso8601String());
                $this->warn('No se pudo sincronizar el buzón. Revisa la conexión en Comunicaciones.');
                \Log::warning('Buzón de comunicaciones pendiente de sincronizar.',['error_type'=>get_class($e)]);
            }
        }
        $limit=max(1,min(100,(int)$this->option('limit')));
        if (Schema::hasTable('communication_automation_tasks')) {
            \DB::table('communication_automation_tasks')->where(fn ($q)=>$q->where('status','pending')->orWhere(fn ($q)=>$q->where('status','processing')->where('leased_until','<',now())))
                ->orderBy('id')->limit($limit)->get()->each(fn ($task)=>app(\App\Services\CommunicationAutomation::class)->process($task->id));
        }
        // An interrupted provider call is reviewed instead of being sent a second time.
        CommunicationMessage::where('status','processing')->where('leased_until','<',now())->update(['status'=>'uncertain','error_code'=>'process_interrupted']);
        CrmQuoteAutomationTask::where(fn ($q)=>$q->where('status','pending')->orWhere(fn ($p)=>$p->where('status','processing')->where('leased_until','<',now())))
            ->orderBy('id')->limit($limit)->get()->each(fn ($task)=>app(\App\Services\CrmQuoteAutomationService::class)->process($task->id));
        CommunicationMessage::where('direction','out')->where('status','pending')->where('kind','!=','balance_reminder')->orderBy('id')->limit($limit)->get()
            ->each(fn ($message)=>app(\App\Services\CommunicationService::class)->send($message));
        $this->info('Comunicaciones pendientes procesadas.'); return self::SUCCESS;
    }
}
