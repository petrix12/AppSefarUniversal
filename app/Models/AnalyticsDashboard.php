<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnalyticsDashboard extends Model
{
    protected $fillable = ['name'];

    public function widgets()
    {
        return $this->hasMany(AnalyticsWidget::class)->orderBy('sort_order')->orderBy('id');
    }
}
