<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrmQuoteBatch extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['prototype'=>'array','confirmed_at'=>'datetime','completed_at'=>'datetime','cancelled_at'=>'datetime'];
    public function recipients() { return $this->hasMany(CrmQuoteBatchRecipient::class,'batch_id'); }
    public function servicio() { return $this->belongsTo(Servicio::class); }
}
