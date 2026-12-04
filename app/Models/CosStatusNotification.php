<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CosStatusNotification extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'previous_status' => 'array', 'current_status' => 'array', 'revision' => 'integer',
        'started_at' => 'datetime', 'sent_at' => 'datetime',
    ];

    public function user() { return $this->belongsTo(User::class); }
    public function mailLog() { return $this->belongsTo(AppMailLog::class, 'app_mail_log_id'); }
}
