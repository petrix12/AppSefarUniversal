<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmFollowup extends Model
{
    protected $guarded=['id'];
    protected $casts=['context'=>'encrypted:array','prepared_at'=>'datetime'];
    public function recipients(){return $this->hasMany(CrmFollowupRecipient::class,'followup_id');}
    public function client(){return $this->belongsTo(User::class,'client_id');}
    public function lead(){return $this->belongsTo(Lead::class,'lead_id');}
    public function owner(){return $this->belongsTo(User::class,'owner_id');}
    public function task(){return $this->belongsTo(Task::class);}
}
