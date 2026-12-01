<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrmQuoteBatchRecipient extends Model
{
    public const STATUSES = ['eligible'=>'Listo para revisar','pending'=>'Pendiente de envío','processing'=>'Preparando envío',
        'sent'=>'Enviado','invalid'=>'Correo inválido','duplicate'=>'Duplicado en la lista','blocked'=>'Envío bloqueado',
        'skipped'=>'Omitido','not_selected'=>'No seleccionado','uncertain'=>'Revisar envío','failed'=>'Preparación fallida','cancelled'=>'Cancelado'];
    protected $guarded = ['id'];
    protected $casts = ['sent_at'=>'datetime','selected'=>'boolean'];
    public function batch() { return $this->belongsTo(CrmQuoteBatch::class,'batch_id'); }
    public function quote() { return $this->belongsTo(CrmQuote::class,'crm_quote_id'); }
}
