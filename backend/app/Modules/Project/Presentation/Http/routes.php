<?php

use App\Modules\Project\Presentation\Http\Controllers\ProjectBoardController;
use App\Modules\Project\Presentation\Http\Controllers\ProjectColumnController;
use App\Modules\Project\Presentation\Http\Controllers\ProjectController;
use App\Modules\Project\Presentation\Http\Controllers\ProjectLabelController;
use App\Modules\Project\Presentation\Http\Controllers\SprintController;
use App\Modules\Project\Presentation\Http\Controllers\TaskController;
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
    Route::get('{workspace}/member-candidates', [WorkspaceController::class, 'memberCandidates'])->middleware('permission:project_workspace.manage_members')->whereUuid('workspace');
    Route::post('{workspace}/members', [WorkspaceController::class, 'addMember'])->middleware('permission:project_workspace.manage_members')->whereUuid('workspace');
    Route::patch('{workspace}/members/{user}', [WorkspaceController::class, 'updateMember'])->middleware('permission:project_workspace.manage_members')->whereUuid(['workspace', 'user']);
    Route::delete('{workspace}/members/{user}', [WorkspaceController::class, 'removeMember'])->middleware('permission:project_workspace.manage_members')->whereUuid(['workspace', 'user']);
});

// Projects of the tenant named by X-Tenant-ID: people only; the project.* scope and the role in the project or its
// workspace decide which ones. The status, archiving and restoring change the project, so they ask project.update; so
// do its labels, the columns of its board and its sprints.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('projects')->group(function () {
    Route::get('/', [ProjectController::class, 'index'])->middleware('permission:project.view');
    Route::post('/', [ProjectController::class, 'store'])->middleware('permission:project.create');
    Route::get('{project}', [ProjectController::class, 'show'])->middleware('permission:project.view')->whereUuid('project');
    Route::patch('{project}', [ProjectController::class, 'update'])->middleware('permission:project.update')->whereUuid('project');
    Route::delete('{project}', [ProjectController::class, 'destroy'])->middleware('permission:project.delete')->whereUuid('project');
    Route::post('{project}/status', [ProjectController::class, 'changeStatus'])->middleware('permission:project.update')->whereUuid('project');
    Route::post('{project}/archive', [ProjectController::class, 'archive'])->middleware('permission:project.update')->whereUuid('project');
    Route::post('{project}/restore', [ProjectController::class, 'restore'])->middleware('permission:project.update')->whereUuid('project');
    Route::get('{project}/members', [ProjectController::class, 'members'])->middleware('permission:project.view')->whereUuid('project');
    Route::get('{project}/member-candidates', [ProjectController::class, 'memberCandidates'])->middleware('permission:project.manage_members')->whereUuid('project');
    Route::post('{project}/members', [ProjectController::class, 'addMember'])->middleware('permission:project.manage_members')->whereUuid('project');
    Route::patch('{project}/members/{user}', [ProjectController::class, 'updateMember'])->middleware('permission:project.manage_members')->whereUuid(['project', 'user']);
    Route::delete('{project}/members/{user}', [ProjectController::class, 'removeMember'])->middleware('permission:project.manage_members')->whereUuid(['project', 'user']);
    Route::get('{project}/labels', [ProjectLabelController::class, 'index'])->middleware('permission:project.view')->whereUuid('project');
    Route::post('{project}/labels', [ProjectLabelController::class, 'store'])->middleware('permission:project.update')->whereUuid('project');
    Route::patch('{project}/labels/{label}', [ProjectLabelController::class, 'update'])->middleware('permission:project.update')->whereUuid(['project', 'label']);
    Route::delete('{project}/labels/{label}', [ProjectLabelController::class, 'destroy'])->middleware('permission:project.update')->whereUuid(['project', 'label']);
    // The board shows the project's columns and its tasks: both permissions, and the scope of each.
    Route::get('{project}/board', [ProjectBoardController::class, 'show'])->middleware(['permission:project.view', 'permission:task.view'])->whereUuid('project');
    Route::get('{project}/columns', [ProjectColumnController::class, 'index'])->middleware('permission:project.view')->whereUuid('project');
    Route::post('{project}/columns', [ProjectColumnController::class, 'store'])->middleware('permission:project.update')->whereUuid('project');
    Route::put('{project}/columns/order', [ProjectColumnController::class, 'reorder'])->middleware('permission:project.update')->whereUuid('project');
    Route::patch('{project}/columns/{column}', [ProjectColumnController::class, 'update'])->middleware('permission:project.update')->whereUuid(['project', 'column']);
    Route::delete('{project}/columns/{column}', [ProjectColumnController::class, 'destroy'])->middleware('permission:project.update')->whereUuid(['project', 'column']);
    Route::get('{project}/sprints', [SprintController::class, 'index'])->middleware('permission:project.view')->whereUuid('project');
    Route::post('{project}/sprints', [SprintController::class, 'store'])->middleware('permission:project.update')->whereUuid('project');
    Route::get('{project}/sprints/{sprint}', [SprintController::class, 'show'])->middleware('permission:project.view')->whereUuid(['project', 'sprint']);
    Route::patch('{project}/sprints/{sprint}', [SprintController::class, 'update'])->middleware('permission:project.update')->whereUuid(['project', 'sprint']);
    Route::delete('{project}/sprints/{sprint}', [SprintController::class, 'destroy'])->middleware('permission:project.update')->whereUuid(['project', 'sprint']);
    Route::get('{project}/sprints/{sprint}/burndown', [SprintController::class, 'burndown'])->middleware('permission:project.view')->whereUuid(['project', 'sprint']);
    Route::post('{project}/sprints/{sprint}/start', [SprintController::class, 'start'])->middleware('permission:project.update')->whereUuid(['project', 'sprint']);
    Route::post('{project}/sprints/{sprint}/complete', [SprintController::class, 'complete'])->middleware('permission:project.update')->whereUuid(['project', 'sprint']);
});

// Tasks of the tenant named by X-Tenant-ID, in one flat list whatever their project: people only; the task.* scope and
// the role in the project decide which ones. The status, the place on the board, the sprint, the assignee and the labels change the task: task.update.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->prefix('tasks')->group(function () {
    Route::get('/', [TaskController::class, 'index'])->middleware('permission:task.view');
    Route::post('/', [TaskController::class, 'store'])->middleware('permission:task.create');
    Route::get('{task}', [TaskController::class, 'show'])->middleware('permission:task.view')->whereUuid('task');
    Route::patch('{task}', [TaskController::class, 'update'])->middleware('permission:task.update')->whereUuid('task');
    Route::delete('{task}', [TaskController::class, 'destroy'])->middleware('permission:task.delete')->whereUuid('task');
    Route::post('{task}/status', [TaskController::class, 'changeStatus'])->middleware('permission:task.update')->whereUuid('task');
    Route::post('{task}/move', [TaskController::class, 'move'])->middleware('permission:task.update')->whereUuid('task');
});
