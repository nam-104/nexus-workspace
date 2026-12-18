<?php

use App\Modules\Tenant\Presentation\Http\Controllers\AdminTenantController;
use App\Modules\Tenant\Presentation\Http\Controllers\IntegrationTokenController;
use App\Modules\Tenant\Presentation\Http\Controllers\InvitationAcceptanceController;
use App\Modules\Tenant\Presentation\Http\Controllers\InvitationController;
use App\Modules\Tenant\Presentation\Http\Controllers\MemberController;
use App\Modules\Tenant\Presentation\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

// Routes of the Tenant module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// The workspaces of the signed-in user. No tenant is chosen yet, so no `tenant` middleware.
Route::middleware(['auth:sanctum', 'human'])->get('workspaces', [WorkspaceController::class, 'index']);

// Integration tokens of the workspace named by X-Tenant-ID; only a person (not a token) who may manage them.
// The people of the workspace named by X-Tenant-ID (profile and roles come from the other modules through contracts).
Route::middleware(['auth:sanctum', 'human', 'tenant'])->get('members', [MemberController::class, 'index'])->middleware('permission:member.view');

// A member and their employee record: one to one, written on both sides (member.update; the employee is checked against the
// data scope of employee.view inside).
Route::middleware(['auth:sanctum', 'human', 'tenant', 'permission:member.update'])->prefix('members/{user}/employee')->whereUuid('user')->group(function () {
    Route::put('/', [MemberController::class, 'linkEmployee']);
    Route::delete('/', [MemberController::class, 'unlinkEmployee']);
});

// A member suspended by hand and let back in (member.update): the owner and the person themselves cannot be suspended, and a member
// whose employee has left is not let back until the employee or the link is dealt with.
Route::middleware(['auth:sanctum', 'human', 'tenant', 'permission:member.update'])->prefix('members/{user}')->whereUuid('user')->group(function () {
    Route::post('suspend', [MemberController::class, 'suspend']);
    Route::post('reactivate', [MemberController::class, 'reactivate']);
});

// What a person does with the invitation they were sent: no sign-in and no workspace chosen, the token is the key.
Route::post('invitations/inspect', [InvitationAcceptanceController::class, 'inspect']);
Route::post('invitations/accept', [InvitationAcceptanceController::class, 'accept']);

// Invitations to the workspace named by X-Tenant-ID: people only, who may invite.
Route::middleware(['auth:sanctum', 'human', 'tenant', 'permission:member.invite'])->prefix('invitations')->group(function () {
    Route::get('/', [InvitationController::class, 'index']);
    Route::post('/', [InvitationController::class, 'store']);
    Route::post('{invitation}/resend', [InvitationController::class, 'resend'])->whereUuid('invitation');
    Route::delete('{invitation}', [InvitationController::class, 'destroy'])->whereUuid('invitation');
});

Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('integration-tokens')->group(function () {
    Route::post('/', [IntegrationTokenController::class, 'store']);
    Route::get('/', [IntegrationTokenController::class, 'index']);
    Route::delete('{token}', [IntegrationTokenController::class, 'destroy'])->whereUuid('token');
});

// Platform administration: platform administrators only (404 for anyone else), across workspaces, so no `tenant` middleware.
Route::middleware(['auth:sanctum', 'platform.admin', 'human'])->prefix('admin')->group(function () {
    Route::get('tenants', [AdminTenantController::class, 'index']);
    Route::post('tenants', [AdminTenantController::class, 'store']);
});

// Probe of the tenant kernel: answers with the tenant the request was verified for.
// Cookie session of the SPA or a Bearer token, through Sanctum.
Route::middleware(['auth:sanctum', 'abilities:workspace:read', 'tenant'])->get('ping-tenant', fn () => [
    'data' => ['tenant_id' => app('current_tenant_id')],
]);
