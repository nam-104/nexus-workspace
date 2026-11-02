<?php

use App\Modules\Identity\Presentation\Http\Controllers\AuthController;
use App\Modules\Identity\Presentation\Http\Controllers\PasswordResetController;
use App\Modules\Identity\Presentation\Http\Controllers\TokenController;
use Illuminate\Support\Facades\Route;

// Routes of the Identity module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

Route::post('auth/login', [AuthController::class, 'login']);
Route::post('auth/forgot-password', [PasswordResetController::class, 'forgot']);
Route::post('auth/reset-password', [PasswordResetController::class, 'reset']);
Route::post('auth/tokens', [TokenController::class, 'store']);

// Routes of a person: a workspace's integration token cannot use them (403).
Route::middleware(['auth:sanctum', 'human'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
    Route::get('auth/tokens', [TokenController::class, 'index']);
    Route::delete('auth/tokens/{token}', [TokenController::class, 'destroy'])->whereUuid('token');
});
