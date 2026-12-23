<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnalyticsReport extends Model
{
    protected $fillable = ['name', 'definition'];
    protected $casts = ['definition' => 'array'];
}
