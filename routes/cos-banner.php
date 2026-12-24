<?php

use App\Http\Controllers\AdminCosBannerController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->prefix('admin/cos-banner')->name('admin.cos-banner.')->group(function () {
    Route::get('/', [AdminCosBannerController::class, 'edit'])->name('edit');
    Route::put('/', [AdminCosBannerController::class, 'update'])->name('update');
});
