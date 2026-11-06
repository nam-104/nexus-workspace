<?php

use App\Modules\Authorization\Presentation\Http\Controllers\MemberRoleController;
use App\Modules\Authorization\Presentation\Http\Controllers\RoleController;
use Illuminate\Support\Facades\Route;

// Routes of the Authorization module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// Roles of the workspace named by X-Tenant-ID: people only, each action behind its role.* permission.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('roles')->group(function () {
    Route::get('/', [RoleController::class, 'index'])->middleware('permission:role.view');
    Route::post('/', [RoleController::class, 'store'])->middleware('permission:role.create');
    Route::get('{role}', [RoleController::class, 'show'])->middleware('permission:role.view')->whereUuid('role');
    Route::patch('{role}', [RoleController::class, 'update'])->middleware('permission:role.update')->whereUuid('role');
    Route::put('{role}/permissions', [RoleController::class, 'updatePermissions'])->middleware('permission:role.update')->whereUuid('role');
    Route::delete('{role}', [RoleController::class, 'destroy'])->middleware('permission:role.delete')->whereUuid('role');
});

// The roles of one member (an active or invited member of the workspace), by user id.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('members/{user}/roles')->whereUuid('user')->group(function () {
    Route::get('/', [MemberRoleController::class, 'show'])->middleware('permission:role.view');
    Route::put('/', [MemberRoleController::class, 'update'])->middleware('permission:role.assign');
});
