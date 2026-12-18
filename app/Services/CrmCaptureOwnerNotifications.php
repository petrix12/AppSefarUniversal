<?php

namespace App\Services;

use App\Jobs\NotifyCaptureOwner;
use App\Mail\CrmCaptureOwnerMail;
use App\Models\{CrmCaptureEvent, CrmCaptureOwnerNotification, User};
use App\Notifications\ClientAppNotification;
use Illuminate\Support\Facades\{DB, Log, Mail, Notification, Schema};
use Illuminate\Support\Str;

class CrmCaptureOwnerNotifications
{
    /** Called in the response transaction; no external effects until it commits. */
    public function prepare(CrmCaptureEvent $event): void
    {
        if (app(CrmFollowupService::class)->ready()) { app(CrmFollowupService::class)->form($event);return; }
        if ($event->kind !== 'crm.form_submitted' || !$event->client_id || !Schema::hasTable('crm_capture_owner_notifications')) return;
        $client = $event->client;
        $owner = $client?->owner_id ? User::find($client->owner_id) : null;
        if (!$client?->hasRole('Cliente') || !$owner || $owner->hasRole('Cliente')) return;

        $notice = CrmCaptureOwnerNotification::firstOrCreate(['capture_event_id' => $event->id], [
            'owner_id' => $owner->id, 'notification_id' => (string) Str::uuid(), 'email_status' => 'pending',
        ]);
        DB::afterCommit(fn () => NotifyCaptureOwner::dispatchAfterResponse($notice->id));
    }

    public function process(int $id): void
    {
        $notice = DB::transaction(function () use ($id) {
            $row = CrmCaptureOwnerNotification::whereKey($id)->lockForUpdate()->first();
            if (!$row) return null;
            $event = $row->event;
            $client = $event?->client;
            $owner = $row->owner;
            // If no channel has delivered yet, use the seller currently assigned to the represented person.
            if ($client?->owner_id && (int) $client->owner_id !== (int) $row->owner_id && !$row->app_notified_at && $row->email_status === 'pending') {
                $owner = User::find($client->owner_id);
                if ($owner && !$owner->hasRole('Cliente')) { $row->update(['owner_id' => $owner->id]);$row->setRelation('owner', $owner); }
            }
            if ($event?->kind !== 'crm.form_submitted' || !$client?->hasRole('Cliente') || !$owner || $owner->hasRole('Cliente')
                || (int) $client->owner_id !== (int) $owner->id) {
                $row->update(['email_status' => 'cancelled', 'error_code' => 'recipient_unavailable']);
                return null;
            }
            if (!$row->app_notified_at && Schema::hasTable('notifications')) {
                $notification = new ClientAppNotification(
                    'Nuevo formulario recibido', $client->name.' completó el formulario «'.($event->asset?->name ?: 'Formulario').'».',
                    $this->responseUrl($event), 'Revisar respuesta', 'crm_form_response', false,
                );
                $notification->id = $row->notification_id;
                if (!$owner->notifications()->whereKey($notification->id)->exists()) Notification::sendNow($owner, $notification, ['database']);
                $row->update(['app_notified_at' => now()]);
            }
            return $row;
        });
        if (!$notice) return;
        if ($notice->email_status === 'sending' && $notice->email_started_at?->gt(now()->subMinutes(5))) return;
        if (in_array($notice->email_status, ['sending', 'uncertain'], true)) { $this->reconcile($notice); return; }
        if ($notice->email_status !== 'pending') return;

        $owner = $notice->owner;
        if (!filter_var($owner->email, FILTER_VALIDATE_EMAIL) || app(EmailDeliveryPolicy::class)->blocked($owner->email)) {
            $notice->update(['email_status' => 'suppressed', 'error_code' => 'email_unavailable']);
            return;
        }
        $event = $notice->event;
        $mail = new CrmCaptureOwnerMail($notice->id, $owner->name, $event->client->name, $event->asset?->name ?: 'Formulario',
            $event->created_at->timezone('America/Caracas')->format('d/m/Y H:i'), $this->responseUrl($event));
        try {
            // A rendering error is safe to retry; claim the email only after its content is ready.
            $mail->render();
        } catch (\Throwable $e) {
            $notice->update(['error_code' => 'preparation_failed']);
            Log::warning('Aviso de formulario pendiente de preparar.', ['notification_id' => $notice->id, 'error_type' => get_class($e)]);
            return;
        }
        if (!CrmCaptureOwnerNotification::whereKey($id)->where('email_status', 'pending')->update([
            'email_status' => 'sending', 'email_started_at' => now(), 'error_code' => null,
        ])) return;
        try {
            $sent = Mail::to($owner->email)->send($mail);
            $notice->update($sent ? ['email_status' => 'sent', 'email_sent_at' => now(), 'error_code' => null]
                : ['email_status' => 'suppressed', 'error_code' => 'delivery_cancelled']);
        } catch (\Throwable $e) {
            // SES/SMTP may accept a message before a timeout: reconcile, never blindly duplicate it.
            $this->reconcile($notice->fresh());
            Log::warning('Aviso por correo de formulario sin confirmar.', ['notification_id' => $notice->id, 'error_type' => get_class($e)]);
        }
    }

    public function responseUrl(CrmCaptureEvent $event): string
    {
        return route('crm.capture.client-responses', ['user' => $event->client_id, 'response' => $event->id]).'#capture-response-'.$event->id;
    }

    private function reconcile(CrmCaptureOwnerNotification $notice): void
    {
        $log = Schema::hasTable('app_mail_logs') ? $notice->mailLog : null;
        if ($log && ($log->accepted_at || in_array($log->status, ['accepted', 'delivered', 'bounced', 'complained'], true))) {
            $notice->update(['email_status' => 'sent', 'email_sent_at' => $log->accepted_at ?: now(), 'error_code' => null]);
        } else {
            $notice->update(['email_status' => 'uncertain', 'error_code' => 'delivery_needs_review']);
        }
    }
}
