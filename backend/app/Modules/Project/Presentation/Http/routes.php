<?php

use App\Modules\Project\Presentation\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

// Routes of the Project module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// Project workspaces of the tenant named by X-Tenant-ID: people only; the project_workspace.* scope and the role in the
// workspace decide which ones.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('project-workspaces')->group(function () {
    Route::get('/', [WorkspaceController::class, 'index'])->middleware('permission:project_workspace.view');
    Route::post('/', [WorkspaceController::class, 'store'])->middleware('permission:project_workspace.create');
    Route::get('{workspace}', [WorkspaceController::class, 'show'])->middleware('permission:project_workspace.view')->whereUuid('workspace');
    Route::patch('{workspace}', [WorkspaceController::class, 'update'])->middleware('permission:project_workspace.update')->whereUuid('workspace');
    Route::delete('{workspace}', [WorkspaceController::class, 'destroy'])->middleware('permission:project_workspace.delete')->whereUuid('workspace');
    Route::get('{workspace}/members', [WorkspaceController::class, 'members'])->middleware('permission:project_workspace.view')->whereUuid('workspace');
    Route::post('{workspace}/members', [WorkspaceController::class, 'addMember'])->middleware('permission:project_workspace.manage_members')->whereUuid('workspace');
    Route::patch('{workspace}/members/{user}', [WorkspaceController::class, 'updateMember'])->middleware('permission:project_workspace.manage_members')->whereUuid(['workspace', 'user']);
    Route::delete('{workspace}/members/{user}', [WorkspaceController::class, 'removeMember'])->middleware('permission:project_workspace.manage_members')->whereUuid(['workspace', 'user']);
});
