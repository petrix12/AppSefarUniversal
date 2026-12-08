<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomationWebhookDelivery extends Model
{
    protected $guarded = [];

    protected $casts = [
        'payload' => 'encrypted:array',
        'processed_at' => 'datetime',
    ];

    protected $hidden = ['payload', 'payload_hash'];

    public function source(): BelongsTo
    {
        return $this->belongsTo(AutomationWebhookSource::class, 'source_id');
    }
}
