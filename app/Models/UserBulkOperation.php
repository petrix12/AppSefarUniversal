<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserBulkOperation extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = ['target_ids' => 'array', 'details' => 'encrypted:array', 'result' => 'array', 'completed_at' => 'datetime'];
}
