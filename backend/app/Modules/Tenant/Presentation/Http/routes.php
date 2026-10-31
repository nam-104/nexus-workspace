<?php

use Illuminate\Support\Facades\Route;

// Routes of the Tenant module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// Probe of the tenant kernel: answers with the tenant the request was verified for.
// Cookie session of the SPA (and, from P1-08, Bearer tokens) through Sanctum.
Route::middleware(['auth:sanctum', 'tenant'])->get('ping-tenant', fn () => [
    'data' => ['tenant_id' => app('current_tenant_id')],
]);
