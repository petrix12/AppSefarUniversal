<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmFollowupRecipient extends Model
{
    protected $guarded=['id'];
    protected $hidden=['email_hash'];
    protected $casts=['email'=>'encrypted','is_owner'=>'boolean','is_interested'=>'boolean','send_email'=>'boolean','app_notified_at'=>'datetime','email_started_at'=>'datetime','email_sent_at'=>'datetime'];
    public function followup(){return $this->belongsTo(CrmFollowup::class,'followup_id');}
    public function user(){return $this->belongsTo(User::class);}
    public function mailLog(){return $this->belongsTo(AppMailLog::class,'app_mail_log_id');}
    public function notification(){return $this->belongsTo(\Illuminate\Notifications\DatabaseNotification::class,'notification_id');}
}
