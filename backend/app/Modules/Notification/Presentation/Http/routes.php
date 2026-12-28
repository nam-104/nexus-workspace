<?php

use App\Modules\Notification\Presentation\Http\Controllers\RealtimeController;
use Illuminate\Support\Facades\Route;

// Routes of the Notification module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// People only, by cookie or by token like everywhere. No single permission: the project is optional, and OpenChannels has to
// ask everything itself, in its order.
Route::middleware(['auth:sanctum', 'human', 'tenant', 'throttle:realtime-subscriptions'])->group(function () {
    Route::post('realtime/subscriptions', [RealtimeController::class, 'open']);
});
