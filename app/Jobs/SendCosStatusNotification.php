<?php

namespace App\Jobs;

use App\Mail\CosStatusChangedMail;
use App\Models\{CosStatusNotification, CosStatusState};
use App\Services\{CosStatusCatalog, CosStatusEmailTemplates, EmailDeliveryPolicy};
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\{Cache, DB, Mail};

class SendCosStatusNotification implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;
    public int $backoff = 30;
    public int $uniqueFor = 300;

    public function __construct(public int $notificationId)
    {
        $this->onConnection(config('cos_notifications.queue_connection', 'cos'));
        $this->onQueue(config('cos_notifications.queue', 'cos-refresh'));
        $this->afterCommit();
    }

    public function uniqueId(): string { return (string) $this->notificationId; }

    public function handle(CosStatusEmailTemplates $templates, CosStatusCatalog $catalog, EmailDeliveryPolicy $policy): void
    {
        if (! config('cos_notifications.enabled', true)) return;
        $lock = Cache::lock('cos.notification.send.'.$this->notificationId, 150);
        if (! $lock->get()) { $this->release(10); return; }
        try {
            $notification = CosStatusNotification::find($this->notificationId);
            if (! $notification) return;
            if ($notification->status === 'sending' || $notification->status === 'uncertain') {
                $this->reconcile($notification);
                return;
            }
            if ($notification->status !== 'pending') return;
            $user = $notification->user;
            if (! $user || ! $user->hasRole('Cliente') || $user->isClientAppAccessBlocked()
                || ! filter_var($user->email, FILTER_VALIDATE_EMAIL) || $policy->blocked($user->email)) {
                $notification->update(['status' => 'suppressed', 'error_code' => 'recipient_unavailable']);
                return;
            }
            // Render before claiming the external effect: rendering failures are safe to retry.
            $content = $templates->render($user, $notification->current_status, $notification->previous_status);
            $mailable = new CosStatusChangedMail($notification->id, $content);
            $mailable->render();
            $claimed = DB::transaction(function () use ($notification, $user, $content, $catalog): bool {
                $row = CosStatusNotification::whereKey($notification->id)->lockForUpdate()->firstOrFail();
                if ($row->status !== 'pending') return false;
                $latest = CosStatusState::where('user_id', $row->user_id)->value('statuses');
                $status = is_array($latest) ? ($latest[(string) $row->cos_id] ?? null) : null;
                if (! $status || (int) ($status['revision'] ?? 0) !== $row->revision
                    || ! hash_equals($catalog->fingerprint($status), $row->status_fingerprint)) {
                    $row->update(['status' => 'superseded', 'error_code' => 'newer_status']);
                    return false;
                }
                $row->update([
                    'status' => 'sending', 'started_at' => now(), 'attempts' => $row->attempts + 1,
                    'recipient' => $user->email, 'subject' => $content['subject'],
                    'template_id' => $content['template_id'] ?? null, 'error_code' => null,
                ]);
                return true;
            });
            if (! $claimed) return;
            try {
                $sent = Mail::to($user->email)->send($mailable);
                CosStatusNotification::whereKey($notification->id)->update($sent
                    ? ['status' => 'sent', 'sent_at' => now(), 'error_code' => null]
                    : ['status' => 'suppressed', 'error_code' => 'delivery_cancelled']);
            } catch (\Throwable) {
                // SMTP/SES can accept a message before a timeout. Never automatically send it twice.
                $notification->refresh();
                $this->reconcile($notification);
            }
        } finally {
            $lock->release();
        }
    }

    private function reconcile(CosStatusNotification $notification): void
    {
        $log = $notification->mailLog;
        if ($log && ($log->accepted_at || in_array($log->status, ['accepted', 'delivered', 'bounced', 'complained'], true))) {
            $notification->update(['status' => 'sent', 'sent_at' => $log->accepted_at ?: now(), 'error_code' => null]);
        } else {
            $notification->update(['status' => 'uncertain', 'error_code' => 'delivery_needs_review']);
        }
    }

    public function failed(?\Throwable $exception): void
    {
        CosStatusNotification::whereKey($this->notificationId)->where('status', 'pending')
            ->update(['status' => 'failed', 'error_code' => 'preparation_failed']);
    }
}
