<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
class DispatchCaptureAutomations extends Command
{
    protected $signature='capture:dispatch {--limit=100}';
    protected $description='Programa automatizaciones pendientes de formularios y CTAs';
    public function handle(): int {
        if (Schema::hasTable('crm_capture_events')) \App\Models\CrmCaptureEvent::whereNull('dispatched_at')->where(fn ($q)=>$q->whereNull('error_code')->orWhere('error_code','dispatch_pending'))->orderBy('id')->limit(max(1,min(500,(int)$this->option('limit'))))->get()->each(fn ($e)=>app(\App\Services\CrmCaptureService::class)->dispatch($e));
        return self::SUCCESS;
    }
}
