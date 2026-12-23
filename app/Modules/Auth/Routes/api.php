<?php

use App\Modules\Auth\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    // Límite por IP holgado para rutas previas a autenticarse (varios cajeros
    // pueden compartir la IP de la oficina). El límite fino por IP/usuario sigue
    // en el controlador (pos_login_intento). Ver 'auth' en RouteServiceProvider.
    Route::post('/login',    [AuthController::class, 'login'])->middleware('throttle:auth');
    Route::post('/refresh',  [AuthController::class, 'refresh']);
    Route::post('/logout',   [AuthController::class, 'logout']);
    Route::get('/agencies',  [AuthController::class, 'agencies'])->middleware('throttle:auth');

    Route::middleware('jwt')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
    });
});
