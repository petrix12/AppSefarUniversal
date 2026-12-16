<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CrmQuoteEmailOptOut extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['opted_out_at'=>'datetime'];
}
