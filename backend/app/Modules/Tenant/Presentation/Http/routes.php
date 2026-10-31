<?php

use Illuminate\Support\Facades\Route;

// Routes of the Tenant module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// Probe of the tenant kernel: answers with the tenant the request was verified for.
// Authentication is the default guard until the Sanctum guards arrive (P1-07).
Route::middleware(['auth', 'tenant'])->get('ping-tenant', fn () => [
    'data' => ['tenant_id' => app('current_tenant_id')],
]);
