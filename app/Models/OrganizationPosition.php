<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationPosition extends Model
{
    protected $fillable = [
        'title', 'employee_name', 'department', 'user_id',
        'hubspot_employee_id', 'monday_employee_id', 'teamleader_employee_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reports_to_id');
    }

    public function secondaryManager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'secondary_reports_to_id');
    }
}
