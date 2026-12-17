<?php

use App\Modules\HRM\Presentation\Http\Controllers\EmployeeController;
use App\Modules\HRM\Presentation\Http\Controllers\EmployeeExportController;
use App\Modules\HRM\Presentation\Http\Controllers\EmployeeImportController;
use Illuminate\Support\Facades\Route;

// Routes of the HRM module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// Employees of the workspace named by X-Tenant-ID: people only; the scope of each employee.* permission decides which ones.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('employees')->group(function () {
    Route::get('/', [EmployeeController::class, 'index'])->middleware('permission:employee.view');
    // Importing a file of employees (P2-08): the file is checked whole, then written by the queue; one import at a time.
    Route::post('imports', [EmployeeImportController::class, 'store'])->middleware('permission:employee.import');
    Route::get('imports/{import}', [EmployeeImportController::class, 'show'])->middleware('permission:employee.import')->whereUuid('import');
    // Exporting the employees of the list as a CSV file (P2-08): the audit is written before the file is answered.
    Route::get('export', [EmployeeExportController::class, 'index'])->middleware(['permission:employee.export', 'permission:employee.view']);
    Route::get('{employee}', [EmployeeController::class, 'show'])->middleware('permission:employee.view')->whereUuid('employee');
    Route::post('/', [EmployeeController::class, 'store'])->middleware('permission:employee.create');
    Route::patch('{employee}', [EmployeeController::class, 'update'])->middleware('permission:employee.update')->whereUuid('employee');
    Route::post('{employee}/status', [EmployeeController::class, 'status'])->middleware('permission:employee.update')->whereUuid('employee');
    Route::delete('{employee}', [EmployeeController::class, 'destroy'])->middleware('permission:employee.delete')->whereUuid('employee');
});
