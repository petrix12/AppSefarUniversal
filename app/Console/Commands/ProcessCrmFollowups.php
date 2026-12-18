<?php
namespace App\Console\Commands;
use App\Models\CrmFollowup;
use App\Services\CrmFollowupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
class ProcessCrmFollowups extends Command
{
    protected $signature='communications:followups {--limit=20}';
    protected $description='Crea tareas y entrega avisos internos y por correo a los interesados';
    public function handle(CrmFollowupService $service): int
    {
        if (!$service->ready()) return self::SUCCESS;
        $hasMailLogs=Schema::hasTable('app_mail_logs');
        CrmFollowup::where(fn($q)=>$q->whereNull('prepared_at')->orWhereHas('recipients',function($r) use ($hasMailLogs) {
            $r->where('email_status','pending')
                ->orWhere(fn($r)=>$r->where('email_status','sending')->where('email_started_at','<=',now()->subMinutes(5)))
                ->orWhere(fn($r)=>$r->whereNotNull('user_id')->whereNull('app_notified_at')->where('email_status','!=','cancelled'));
            // A timeout stays for review; revisit it only when the provider confirms acceptance.
            // Otherwise old uncertain rows can consume the entire batch ahead of new notices.
            if ($hasMailLogs) $r->orWhere(fn($r)=>$r->where('email_status','uncertain')->whereHas('mailLog',fn($m)=>$m
                ->whereNotNull('accepted_at')->orWhereIn('status',['accepted','delivered','bounced','complained'])));
        }))
            ->orderBy('id')->limit(max(1,min(100,(int)$this->option('limit'))))->get()->each(fn($row)=>$service->process($row->id));
        return self::SUCCESS;
    }
}
