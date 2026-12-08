<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationWebhookSource extends Model
{
    protected $guarded = [];

    protected $hidden = ['secret'];

    protected $casts = [
        'secret' => 'encrypted',
        'allowed_events' => 'array',
        'allowed_data_fields' => 'array',
        'is_enabled' => 'boolean',
        'enabled_at' => 'datetime',
    ];

    public function deliveries(): HasMany
    {
        return $this->hasMany(AutomationWebhookDelivery::class, 'source_id');
    }
}
