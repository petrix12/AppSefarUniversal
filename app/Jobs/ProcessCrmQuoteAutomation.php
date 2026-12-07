<?php
namespace App\Jobs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue,SerializesModels};
class ProcessCrmQuoteAutomation implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;
    public int $tries=1;
    public function __construct(public int $taskId) {}
    public function handle(): void { app(\App\Services\CrmQuoteAutomationService::class)->process($this->taskId); }
}
