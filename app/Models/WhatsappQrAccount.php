<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappQrAccount extends Model
{
    protected $guarded=['id'];
    protected $hidden=['phone'];
    protected $casts=['enabled'=>'boolean','phone'=>'encrypted','event_cursor'=>'integer','last_synced_at'=>'datetime'];
}
