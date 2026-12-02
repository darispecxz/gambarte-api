<?php

use App\Modules\Auth\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    // Límite coarse por IP (además del límite fino por IP/usuario en el controlador).
    Route::post('/login',    [AuthController::class, 'login'])->middleware('throttle:20,1');
    Route::post('/refresh',  [AuthController::class, 'refresh']);
    Route::post('/logout',   [AuthController::class, 'logout']);
    Route::get('/agencies',  [AuthController::class, 'agencies'])->middleware('throttle:20,1');

    Route::middleware('jwt')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
    });
});
