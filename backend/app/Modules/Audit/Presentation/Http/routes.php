<?php

use App\Modules\Audit\Presentation\Http\Controllers\AuditLogController;
use Illuminate\Support\Facades\Route;

// Routes of the Audit module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// The audit log of the workspace named by X-Tenant-ID: people only, with audit.view.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('audit-logs')->group(function () {
    Route::get('/', [AuditLogController::class, 'index'])->middleware('permission:audit.view');
});
