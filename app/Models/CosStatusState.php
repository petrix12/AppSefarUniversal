<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CosStatusState extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['statuses' => 'array', 'revision' => 'integer', 'calculated_at' => 'datetime'];

    public function user() { return $this->belongsTo(User::class); }
}
