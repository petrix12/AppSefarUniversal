<?php
namespace App\Console\Commands;
use App\Models\CrmQuoteProfile;
use App\Services\CrmQuoteDeliveryService;
use Illuminate\Console\Command;
class SendCrmQuoteFollowups extends Command
{
    protected $signature = 'followups:crm-quotes {--dry-run}';
    protected $description = 'Envía hasta tres seguimientos de presupuestos cada quince días';
    public function handle(CrmQuoteDeliveryService $service): int
    {
        $sent=0; $skipped=0;
        CrmQuoteProfile::where('followups_enabled',true)->whereNull('stopped_at')->where('next_followup_at','<=',now())
            ->with('quote.client','quote.lead','quote.servicio')->chunkById(100,function ($profiles) use ($service,&$sent,&$skipped) {
                foreach ($profiles as $profile) {
                    try {
                        if (!$service->eligible($profile->quote,$profile)) { $skipped++; continue; }
                        if ($this->option('dry-run')) { $this->line('[DRY] '.$profile->quote->quote_number); continue; }
                        $service->send($profile->quote,true) ? $sent++ : $skipped++;
                    } catch (\Throwable) { $skipped++; }
                }
            });
        $this->line("Enviados: {$sent}; omitidos: {$skipped}."); return self::SUCCESS;
    }
}
