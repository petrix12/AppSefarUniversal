<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmQuoteAutomationTask extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['leased_until' => 'datetime'];
    public function quote() { return $this->belongsTo(CrmQuote::class); }
    public function delivery() { return $this->belongsTo(CrmQuoteDelivery::class, 'delivery_id'); }
    public function message() { return $this->belongsTo(CommunicationMessage::class, 'message_id'); }
}
