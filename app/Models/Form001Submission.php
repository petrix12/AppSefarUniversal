<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Form001Submission extends Model
{
    protected $fillable = ['user_id', 'form_id', 'schema_hash', 'schema_snapshot', 'payload_hash', 'idempotency_key', 'responses', 'files', 'status'];

    protected $hidden = ['responses', 'files', 'schema_snapshot', 'payload_hash'];

    protected $casts = ['responses' => 'encrypted:array', 'files' => 'encrypted:array', 'schema_snapshot' => 'encrypted:array'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
