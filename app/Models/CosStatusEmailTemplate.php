<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CosStatusEmailTemplate extends Model
{
    protected $fillable = ['scope_key', 'cos_id', 'fase_id', 'paso_id', 'subfase_id', 'subject', 'body_html', 'body_text', 'enabled', 'created_by_user_id'];
    protected $casts = ['enabled' => 'boolean'];
}
