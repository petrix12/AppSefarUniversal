<?php

namespace App\Console\Commands;

use App\Models\CrmCaptureOwnerNotification;
use App\Services\CrmCaptureOwnerNotifications;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class NotifyCaptureOwners extends Command
{
    protected $signature = 'capture:notify-owners {--limit=100}';
    protected $description = 'Entrega avisos pendientes de formularios a sus vendedores asignados';

    public function handle(CrmCaptureOwnerNotifications $notifications): int
    {
        if (!Schema::hasTable('crm_capture_owner_notifications')) return self::SUCCESS;
        CrmCaptureOwnerNotification::where(fn ($q) => $q->where('email_status', 'pending')
            ->orWhere(fn ($q) => $q->whereIn('email_status', ['sending', 'uncertain'])->where('email_started_at', '<=', now()->subMinutes(5)))
            ->orWhere(fn ($q) => $q->whereNull('app_notified_at')->where('email_status', '!=', 'cancelled')))
            ->orderBy('id')->limit(max(1, min(500, (int) $this->option('limit'))))->get()
            ->each(fn ($notice) => $notifications->process($notice->id));
        return self::SUCCESS;
    }
}
