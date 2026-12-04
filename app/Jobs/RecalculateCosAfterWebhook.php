<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\ClientCosSnapshotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class RecalculateCosAfterWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 120;
    public int $backoff = 30;

    public function __construct(public int $userId, public string $source)
    {
        $this->onConnection(config('cos_notifications.queue_connection', 'cos'));
        $this->onQueue(config('cos_notifications.queue', 'cos-refresh'));
        $this->afterCommit();
    }

    public function handle(ClientCosSnapshotService $snapshots): void
    {
        $lock = Cache::lock('cos.webhook-recalculation.'.$this->userId, 150);
        if (! $lock->get()) { $this->release(10); return; }
        try {
            $user = User::find($this->userId);
            if (! $user || ! $user->hasRole('Cliente')) return;
            // All input has already been mirrored by the provider worker. No CRM calls or AI are needed.
            $snapshots->rebuildLocal($user, true, $this->source);
        } finally {
            $lock->release();
        }
    }
}
