<?php

use App\Modules\Organization\Presentation\Http\Controllers\DepartmentController;
use App\Modules\Organization\Presentation\Http\Controllers\PositionController;
use App\Modules\Organization\Presentation\Http\Controllers\TeamController;
use Illuminate\Support\Facades\Route;

// Routes of the Organization module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// Departments of the workspace named by X-Tenant-ID: people only; the department.view scope decides which ones.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('departments')->group(function () {
    Route::get('/', [DepartmentController::class, 'index'])->middleware('permission:department.view');
    Route::get('tree', [DepartmentController::class, 'tree'])->middleware('permission:department.view');
    Route::post('/', [DepartmentController::class, 'store'])->middleware('permission:department.create');
    Route::patch('{department}', [DepartmentController::class, 'update'])->middleware('permission:department.update')->whereUuid('department');
    Route::delete('{department}', [DepartmentController::class, 'destroy'])->middleware('permission:department.delete')->whereUuid('department');
    Route::post('{department}/move', [DepartmentController::class, 'move'])->middleware('permission:department.update')->whereUuid('department');
});

// Positions of the workspace named by X-Tenant-ID: people only; on/off permissions, no data scope.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('positions')->group(function () {
    Route::get('/', [PositionController::class, 'index'])->middleware('permission:position.view');
    Route::post('/', [PositionController::class, 'store'])->middleware('permission:position.create');
    Route::patch('{position}', [PositionController::class, 'update'])->middleware('permission:position.update')->whereUuid('position');
    Route::delete('{position}', [PositionController::class, 'destroy'])->middleware('permission:position.delete')->whereUuid('position');
});

// Teams of the workspace named by X-Tenant-ID: people only; the team.* scope decides which ones.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('teams')->group(function () {
    Route::get('/', [TeamController::class, 'index'])->middleware('permission:team.view');
    Route::post('/', [TeamController::class, 'store'])->middleware('permission:team.create');
    Route::patch('{team}', [TeamController::class, 'update'])->middleware('permission:team.update')->whereUuid('team');
    Route::delete('{team}', [TeamController::class, 'destroy'])->middleware('permission:team.delete')->whereUuid('team');
    Route::get('{team}/members', [TeamController::class, 'members'])->middleware('permission:team.view')->whereUuid('team');
    Route::post('{team}/members', [TeamController::class, 'addMember'])->middleware('permission:team.manage_members')->whereUuid('team');
    Route::delete('{team}/members/{employee}', [TeamController::class, 'removeMember'])->middleware('permission:team.manage_members')->whereUuid(['team', 'employee']);
});
