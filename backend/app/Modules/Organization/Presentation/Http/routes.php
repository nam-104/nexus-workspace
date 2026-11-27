<?php

use App\Modules\Organization\Presentation\Http\Controllers\DepartmentController;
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
