<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmQuotePaymentOrder extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['snapshot','lease','checkout_key'];
    protected $casts = ['amount' => 'decimal:2', 'payment_started_at' => 'datetime', 'leased_until' => 'datetime',
        'paid_at' => 'datetime', 'receipt_sent_at' => 'datetime', 'snapshot'=>'array', 'payment_summary'=>'array', 'sequence'=>'integer'];
    public function quote() { return $this->belongsTo(CrmQuote::class, 'crm_quote_id'); }
    public function user() { return $this->belongsTo(User::class); }
    public function recordedBy() { return $this->belongsTo(User::class, 'recorded_by_user_id'); }
    public function purchase() { return $this->belongsTo(Compras::class, 'compra_id'); }
}
