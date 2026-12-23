<?php

use App\Http\Controllers\ClientOwnershipController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'can:notCliente', 'can:crud.users.index', 'throttle:20,1'])->prefix('crud/users/{user}/ownership')->whereNumber('user')->name('client-ownership.')->group(function () {
    Route::patch('/', [ClientOwnershipController::class, 'assign'])->name('assign');
    Route::post('/random', [ClientOwnershipController::class, 'random'])->name('random');
});
