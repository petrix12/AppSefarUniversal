<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CommunicationMessage extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['headers'];
    protected $casts = ['body' => 'encrypted', 'recipients' => 'encrypted:array', 'headers' => 'encrypted:array',
        'sent_at' => 'datetime', 'received_at' => 'datetime', 'handled_at' => 'datetime', 'leased_until' => 'datetime',
        'read_at'=>'datetime','responded_at'=>'datetime','attention_required'=>'boolean'];
    public function response() { return $this->belongsTo(self::class,'response_message_id'); }
    public function internalFollowup(){return $this->hasOne(CrmFollowup::class,'source_id')->where('source_type','email');}
    public function quoteInternalFollowup(){return $this->hasOne(CrmFollowup::class,'source_id','quote_delivery_id')->where('source_type','quote');}
    public function thread() { return $this->belongsTo(CommunicationThread::class, 'thread_id'); }
    public function quote() { return $this->belongsTo(CrmQuote::class); }
    public function quoteDelivery() { return $this->belongsTo(CrmQuoteDelivery::class, 'quote_delivery_id'); }
    public function mailLog() { return $this->belongsTo(AppMailLog::class, 'app_mail_log_id'); }
    public function senderAccount() { return $this->belongsTo(CommunicationMailAccount::class, 'sender_account_id'); }
}
