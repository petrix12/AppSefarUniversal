<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmQuoteDelivery extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['token', 'token_hash', 'snapshot'];
    protected $casts = ['revision'=>'integer', 'sequence'=>'integer', 'token' => 'encrypted', 'snapshot' => 'array', 'sent_at' => 'datetime', 'opened_at' => 'datetime',
        'viewed_at' => 'datetime', 'pdf_downloaded_at' => 'datetime'];
    public function quote() { return $this->belongsTo(CrmQuote::class, 'crm_quote_id'); }
    public function mailLog() { return $this->belongsTo(AppMailLog::class, 'app_mail_log_id'); }
}
