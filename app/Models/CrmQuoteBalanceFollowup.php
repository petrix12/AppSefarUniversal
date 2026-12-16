<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmQuoteBalanceFollowup extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['due_at'=>'datetime', 'last_sent_at'=>'datetime'];
    public function quote() { return $this->belongsTo(CrmQuote::class, 'crm_quote_id'); }
    public function message() { return $this->belongsTo(CommunicationMessage::class, 'message_id'); }
}
