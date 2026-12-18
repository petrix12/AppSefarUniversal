<?php

namespace App\Jobs;

use App\Services\CrmCaptureOwnerNotifications;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};

class NotifyCaptureOwner implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $notificationId) {}

    public function handle(CrmCaptureOwnerNotifications $notifications): void { $notifications->process($this->notificationId); }
}
