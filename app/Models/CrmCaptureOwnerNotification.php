<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrmCaptureOwnerNotification extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['app_notified_at' => 'datetime', 'email_started_at' => 'datetime', 'email_sent_at' => 'datetime'];

    public function event() { return $this->belongsTo(CrmCaptureEvent::class, 'capture_event_id'); }
    public function owner() { return $this->belongsTo(User::class, 'owner_id'); }
    public function mailLog() { return $this->belongsTo(AppMailLog::class, 'app_mail_log_id'); }
}
