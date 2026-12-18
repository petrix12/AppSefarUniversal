<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmCaptureEvent extends Model
{
    protected $guarded=['id'];
    protected $casts=['data'=>'encrypted:array','field_snapshot'=>'encrypted:array','dispatched_at'=>'datetime'];
    public function asset(){return $this->belongsTo(CrmCaptureAsset::class,'asset_id');}
    public function client(){return $this->belongsTo(User::class,'client_id');}
    public function lead(){return $this->belongsTo(Lead::class,'lead_id');}
}
