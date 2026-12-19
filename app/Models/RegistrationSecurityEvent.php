<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RegistrationSecurityEvent extends Model
{
    protected $guarded = [];
    protected $casts = ['occurred_at' => 'datetime', 'sampled' => 'boolean', 'trusted_proxy' => 'boolean'];
    public function user() { return $this->belongsTo(User::class); }
}
