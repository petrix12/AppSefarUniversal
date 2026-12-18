<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmCaptureAsset extends Model
{
    protected $guarded=['id'];
    protected $casts=['fields'=>'array','is_active'=>'boolean'];
    public function events(){return $this->hasMany(CrmCaptureEvent::class,'asset_id');}
    public function owner(){return $this->belongsTo(User::class,'owner_id');}
    public function form(){return $this->belongsTo(self::class,'form_id');}
}
