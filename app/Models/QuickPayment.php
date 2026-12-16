<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class QuickPayment extends Model
{
    protected $guarded=['id'];
    protected $hidden=['token_hash','payer_name','payer_email','checkout_url','match_note','payment_concept'];
    protected $casts=['payer_name'=>'encrypted','payer_email'=>'encrypted','checkout_url'=>'encrypted','match_note'=>'encrypted','payment_concept'=>'encrypted','amount_minor'=>'integer',
        'last_checked_at'=>'datetime','checkout_started_at'=>'datetime','paid_at'=>'datetime','notification_sent_at'=>'datetime','notification_leased_until'=>'datetime','matched_at'=>'datetime','notification_failed'=>'boolean'];
    public function invoice() { return $this->belongsTo(Factura::class,'factura_id'); }
    public function matchedClient() { return $this->belongsTo(User::class,'matched_client_id'); }
    public function quotePayment() { return $this->hasOne(CrmQuotePaymentOrder::class,'payment_intent_id','payment_intent_id'); }
}
