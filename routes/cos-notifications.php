<?php

use App\Http\Controllers\CosStatusEmailTemplateController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'can:administrador'])->prefix('admin/cos-notifications')->name('cos-notifications.')->group(function () {
    Route::get('/templates', [CosStatusEmailTemplateController::class, 'templates'])->name('templates.index');
    Route::post('/templates', [CosStatusEmailTemplateController::class, 'store'])->name('templates.store');
    Route::post('/templates/generate', [CosStatusEmailTemplateController::class, 'generate'])->middleware('throttle:5,1')->name('templates.generate');
    Route::get('/templates/{template}/edit', [CosStatusEmailTemplateController::class, 'edit'])->whereNumber('template')->name('templates.edit');
    Route::put('/templates/{template}', [CosStatusEmailTemplateController::class, 'update'])->whereNumber('template')->name('templates.update');
});
