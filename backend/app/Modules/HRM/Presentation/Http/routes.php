<?php

use App\Modules\HRM\Presentation\Http\Controllers\EmployeeController;
use Illuminate\Support\Facades\Route;

// Routes of the HRM module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// Employees of the workspace named by X-Tenant-ID: people only; the employee.view scope decides which ones.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('employees')->group(function () {
    Route::get('/', [EmployeeController::class, 'index'])->middleware('permission:employee.view');
});
