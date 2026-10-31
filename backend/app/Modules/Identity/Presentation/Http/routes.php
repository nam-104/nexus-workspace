<?php

use App\Modules\Identity\Presentation\Http\Controllers\AuthController;
use App\Modules\Identity\Presentation\Http\Controllers\PasswordResetController;
use Illuminate\Support\Facades\Route;

// Routes of the Identity module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

Route::post('auth/login', [AuthController::class, 'login']);
Route::post('auth/forgot-password', [PasswordResetController::class, 'forgot']);
Route::post('auth/reset-password', [PasswordResetController::class, 'reset']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
});
