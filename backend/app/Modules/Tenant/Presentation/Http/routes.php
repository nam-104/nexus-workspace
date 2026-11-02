<?php

use App\Modules\Tenant\Presentation\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

// Routes of the Tenant module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// The workspaces of the signed-in user. No tenant is chosen yet, so no `tenant` middleware.
Route::middleware('auth:sanctum')->get('workspaces', [WorkspaceController::class, 'index']);

// Probe of the tenant kernel: answers with the tenant the request was verified for.
// Cookie session of the SPA or a Bearer token, through Sanctum.
Route::middleware(['auth:sanctum', 'tenant'])->get('ping-tenant', fn () => [
    'data' => ['tenant_id' => app('current_tenant_id')],
]);
