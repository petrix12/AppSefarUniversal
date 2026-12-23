<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnalyticsWidget extends Model
{
    protected $fillable = ['analytics_report_id', 'sort_order'];

    public function report()
    {
        return $this->belongsTo(AnalyticsReport::class, 'analytics_report_id');
    }
}
