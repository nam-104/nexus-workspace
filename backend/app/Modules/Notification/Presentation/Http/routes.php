<?php

use App\Modules\Notification\Presentation\Http\Controllers\NotificationController;
use App\Modules\Notification\Presentation\Http\Controllers\RealtimeController;
use Illuminate\Support\Facades\Route;

// Routes of the Notification module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// People only, by cookie or by token like everywhere. No single permission: the project is optional, and OpenChannels has to
// ask everything itself, in its order.
Route::middleware(['auth:sanctum', 'human', 'tenant', 'throttle:realtime-subscriptions'])->group(function () {
    Route::post('realtime/subscriptions', [RealtimeController::class, 'open']);
});

// The caller's own, so there is no permission to ask for; NotificationReader leaves out what they may not see any more.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->group(function () {
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])->whereUuid('notification');
    Route::get('notification-preferences', [NotificationController::class, 'preferences']);
    Route::patch('notification-preferences', [NotificationController::class, 'changePreference']);
});
