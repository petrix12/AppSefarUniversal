<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PendingRegistration extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['email', 'email_hash', 'token_hash', 'session_hash'];
    protected $casts = ['email' => 'encrypted', 'verified_at' => 'datetime', 'expires_at' => 'datetime'];
}
