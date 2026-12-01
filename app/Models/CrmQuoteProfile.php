<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmQuoteProfile extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['revision'=>'integer','followup_count'=>'integer','content' => 'array', 'followups_enabled' => 'boolean', 'next_followup_at' => 'datetime',
        'first_sent_at' => 'datetime', 'last_sent_at' => 'datetime', 'stopped_at' => 'datetime', 'responded_at' => 'datetime'];
    public function quote() { return $this->belongsTo(CrmQuote::class, 'crm_quote_id'); }
    public function template() { return $this->belongsTo(CrmQuoteTemplate::class); }
}
