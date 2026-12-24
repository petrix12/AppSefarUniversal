<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuickPaymentAllocation extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['beneficiary_details', 'match_note'];
    protected $casts = [
        'beneficiary_details' => 'encrypted:array', 'match_note' => 'encrypted',
        'amount_minor' => 'integer', 'position' => 'integer', 'matched_at' => 'datetime', 'checked_at' => 'datetime',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(QuickPayment::class, 'quick_payment_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Factura::class, 'factura_id');
    }

    public function matchedClient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_client_id');
    }
}
