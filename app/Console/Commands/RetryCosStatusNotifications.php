<?php

namespace App\Console\Commands;

use App\Jobs\SendCosStatusNotification;
use App\Models\CosStatusNotification;
use App\Services\CosStatusChangeTracker;
use Illuminate\Console\Command;

class RetryCosStatusNotifications extends Command
{
    protected $signature = 'cos:dispatch-status-notifications {--limit=50}';
    protected $description = 'Recupera avisos COS pendientes sin reenviar entregas de resultado incierto.';

    public function handle(CosStatusChangeTracker $tracker): int
    {
        if (! $tracker->ready() || ! config('cos_notifications.enabled', true)) return self::SUCCESS;
        $count = 0;
        CosStatusNotification::where(function ($query): void {
            $query->where('status', 'pending')->orWhere(function ($query): void {
                $query->where('status', 'sending')->where('started_at', '<', now()->subMinutes(5));
            })->orWhere(function ($query): void {
                // A late SES event can resolve a timeout. These jobs only reconcile the log;
                // the sender never sends again while a notification is uncertain.
                $query->where('status', 'uncertain')->whereHas('mailLog', function ($log): void {
                    $log->whereNotNull('accepted_at')->orWhereIn('status', ['accepted', 'delivered', 'bounced', 'complained']);
                });
            });
        })->orderBy('id')->limit(max(1, min(500, (int) $this->option('limit'))))->get()
            ->each(function ($row) use (&$count): void { SendCosStatusNotification::dispatch($row->id); $count++; });
        $this->info('Avisos COS puestos en cola: '.$count);
        return self::SUCCESS;
    }
}
