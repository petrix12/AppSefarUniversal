<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CrmQuote extends Model
{
    use SoftDeletes;

    public const STATUSES = [
        'draft' => 'Borrador',
        'sent' => 'Enviado',
        'accepted' => 'Aceptado',
        'rejected' => 'Rechazado',
        'expired' => 'Vencido',
        'paid' => 'Pagado',
        'partially_paid' => 'Abonado parcialmente',
    ];

    protected $fillable = [
        'quote_number', 'lead_id', 'client_id', 'created_by_user_id', 'title', 'description',
        'subtotal', 'tax_amount', 'total', 'currency', 'status', 'valid_until', 'servicio_id',
    ];

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'subtotal' => 'decimal:2', 'tax_amount' => 'decimal:2', 'total' => 'decimal:2'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CrmQuoteItem::class)->orderBy('position');
    }

    public function servicio() { return $this->belongsTo(Servicio::class); }
    public function profile() { return $this->hasOne(CrmQuoteProfile::class); }
    public function deliveries() { return $this->hasMany(CrmQuoteDelivery::class)->latest('id'); }
    public function latestSentDelivery()
    {
        return $this->hasOne(CrmQuoteDelivery::class)->ofMany(['id'=>'max'],fn ($query)=>$query->where('status','sent'));
    }
    public function paymentOrders() { return $this->hasMany(CrmQuotePaymentOrder::class); }
    public function paymentOrder() { return $this->hasOne(CrmQuotePaymentOrder::class)->latestOfMany(); }
    public function activePaymentOrder() { return $this->hasOne(CrmQuotePaymentOrder::class,'active_quote_id'); }
    public function balanceFollowup() { return $this->hasOne(CrmQuoteBalanceFollowup::class); }
    public function paidCents(): int
    {
        return \App\Support\QuoteMoney::cents($this->paymentOrders()->where('status','paid')->sum('amount'));
    }
    public function balanceCents(): int
    {
        return max(0,\App\Support\QuoteMoney::cents($this->total)-$this->paidCents());
    }
    public function isExpired(): bool
    {
        return $this->valid_until && $this->valid_until->format('Y-m-d') < now('America/Caracas')->format('Y-m-d');
    }
}
