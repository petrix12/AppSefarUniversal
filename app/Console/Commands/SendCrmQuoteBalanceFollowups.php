<?php
namespace App\Console\Commands;
use App\Models\CrmQuoteBalanceFollowup;
use App\Services\CrmQuoteBalanceFollowups;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
class SendCrmQuoteBalanceFollowups extends Command
{
    protected $signature = 'followups:quote-balances {--dry-run} {--limit=100}';
    protected $description = 'Recuerda cada 30 días los saldos pendientes de presupuestos abonados';
    public function handle(CrmQuoteBalanceFollowups $service): int
    {
        if (!Schema::hasTable('crm_quote_balance_followups')) return self::SUCCESS;
        $rows=CrmQuoteBalanceFollowup::where(fn ($q)=>$q->where(fn ($s)=>$s->where('status','scheduled')->where('due_at','<=',now()))
            ->orWhere(fn ($p)=>$p->where('status','processing')->where('updated_at','<',now()->subMinutes(10))))
            ->orderBy('due_at')->limit(max(1,min(1000,(int)$this->option('limit'))))->get();
        $sent=0; $review=0;
        foreach ($rows as $row) {
            if ($this->option('dry-run')) { $this->line('[DRY] Presupuesto '.$row->crm_quote_id); continue; }
            try { $result=$service->process($row); $sent+=(int)($result==='sent'); $review+=(int)($result==='review'); }
            catch (\Throwable $exception) { $review++; \Log::warning('No se procesó un recordatorio de saldo.',['followup_id'=>$row->id,'error_type'=>get_class($exception)]); }
        }
        $this->info("Enviados: {$sent}; para revisión: {$review}."); return self::SUCCESS;
    }
}
