<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmQuoteTemplate extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['content' => 'array', 'revision'=>'integer'];
    public function servicio() { return $this->belongsTo(Servicio::class); }
}
