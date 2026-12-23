<?php

use App\Http\Controllers\AnalyticsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'can:reports.build', 'throttle:30,1'])->prefix('reportes/generador')->name('analytics.')->group(function () {
    Route::get('/', [AnalyticsController::class, 'listing'])->name('index');
    Route::get('/catalogo/{module}', [AnalyticsController::class, 'catalog'])->name('catalog');
    Route::post('/vista-previa', [AnalyticsController::class, 'preview'])->name('preview');
    Route::post('/exportar', [AnalyticsController::class, 'export'])->middleware('throttle:5,1')->name('export');
    Route::post('/reportes', [AnalyticsController::class, 'saveReport'])->name('reports.store');
    Route::put('/reportes/{report}', [AnalyticsController::class, 'saveReport'])->whereNumber('report')->name('reports.update');
    Route::delete('/reportes/{report}', [AnalyticsController::class, 'deleteReport'])->whereNumber('report')->name('reports.destroy');
    Route::post('/dashboards', [AnalyticsController::class, 'saveDashboard'])->name('dashboards.store');
    Route::get('/dashboards/{dashboard}', [AnalyticsController::class, 'dashboard'])->whereNumber('dashboard')->name('dashboards.show');
    Route::delete('/dashboards/{dashboard}', [AnalyticsController::class, 'deleteDashboard'])->whereNumber('dashboard')->name('dashboards.destroy');
    Route::post('/dashboards/{dashboard}/widgets', [AnalyticsController::class, 'addWidget'])->whereNumber('dashboard')->name('widgets.store');
    Route::delete('/dashboards/{dashboard}/widgets/{widget}', [AnalyticsController::class, 'deleteWidget'])->whereNumber(['dashboard', 'widget'])->name('widgets.destroy');
});
