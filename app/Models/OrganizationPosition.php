<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationPosition extends Model
{
    protected $fillable = [
        'title', 'employee_name', 'department', 'user_id', 'is_vacant',
        'hubspot_employee_id', 'monday_employee_id', 'teamleader_employee_id',
    ];

    protected $casts = ['is_vacant' => 'boolean'];

    public function getIsVacantAttribute($value): bool
    {
        if ($this->user?->isInternalUser()) {
            return false;
        }

        return trim((string) $this->employee_name) === ''
            || mb_strtolower(trim($this->employee_name)) === 'vacante';
    }

    public function getOccupantNameAttribute(): string
    {
        return $this->user?->isInternalUser()
            ? $this->user->name
            : ($this->is_vacant ? 'Vacante' : $this->employee_name);
    }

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
