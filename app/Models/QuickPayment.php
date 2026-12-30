<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class QuickPayment extends Model
{
    protected $guarded=['id'];
    protected $hidden=['token_hash','payer_name','payer_email','checkout_url','match_note','payment_concept','payment_details'];
    protected $casts=['payer_name'=>'encrypted','payer_email'=>'encrypted','checkout_url'=>'encrypted','match_note'=>'encrypted','payment_concept'=>'encrypted','amount_minor'=>'integer',
        'payment_details'=>'encrypted:array','reconciliation_checked_at'=>'datetime',
        'last_checked_at'=>'datetime','checkout_started_at'=>'datetime','paid_at'=>'datetime','notification_sent_at'=>'datetime','notification_leased_until'=>'datetime','matched_at'=>'datetime','notification_failed'=>'boolean'];
    public function isBankTransfer(): bool
    {
        return $this->payment_method === 'bank_transfer';
    }
    public function receiptConcept(): string
    {
        $details = $this->payment_details ?? [];
        $generated = self::descriptionFromDetails($details);
        if (blank($this->payment_concept) || $this->payment_concept === $generated || $this->payment_concept === ($details['service_label'] ?? null)) {
            return $generated;
        }
        return self::descriptionFromDetails($details, $this->payment_concept);
    }
    public static function descriptionFromDetails(array $details, ?string $legacyConcept = null): string
    {
        $kind = ['full' => 'Pago completo', 'deposit' => 'Inicial', 'installment' => 'Abono'][$details['payment_kind'] ?? ''] ?? null;
        return mb_substr(implode(' · ', array_filter([
            $details['service_label'] ?? null, $kind, $legacyConcept,
            filled($details['quote_reference'] ?? null) ? 'Referencia: '.$details['quote_reference'] : null,
        ])), 0, 500);
    }
    public function invoice() { return $this->belongsTo(Factura::class,'factura_id'); }
    public function matchedClient() { return $this->belongsTo(User::class,'matched_client_id'); }
    public function quotePayment() { return $this->hasOne(CrmQuotePaymentOrder::class,'payment_intent_id','payment_intent_id'); }
    public function allocations() { return $this->hasMany(QuickPaymentAllocation::class); }
}
