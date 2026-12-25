<?php

use App\Modules\Work\Presentation\Http\Controllers\ActivityController;
use App\Modules\Work\Presentation\Http\Controllers\CommentController;
use Illuminate\Support\Facades\Route;

// Routes of the Work module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// Comments of the tenant named by X-Tenant-ID: people only. Who sees the task or the project sees its comments. Deleting
// has no single permission (the writer, who runs the project, or comment.moderate): CommentAccess asks.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->group(function () {
    Route::get('tasks/{task}/comments', [CommentController::class, 'indexOfTask'])->middleware('permission:task.view')->whereUuid('task');
    Route::post('tasks/{task}/comments', [CommentController::class, 'storeOnTask'])->middleware(['permission:task.view', 'permission:comment.create'])->whereUuid('task');
    Route::get('projects/{project}/comments', [CommentController::class, 'indexOfProject'])->middleware('permission:project.view')->whereUuid('project');
    Route::post('projects/{project}/comments', [CommentController::class, 'storeOnProject'])->middleware(['permission:project.view', 'permission:comment.create'])->whereUuid('project');
    Route::patch('comments/{comment}', [CommentController::class, 'update'])->middleware('permission:comment.create')->whereUuid('comment');
    Route::delete('comments/{comment}', [CommentController::class, 'destroy'])->whereUuid('comment');

    // What was done, by whoever sees the task or the project: only read.
    Route::get('tasks/{task}/activities', [ActivityController::class, 'indexOfTask'])->middleware('permission:task.view')->whereUuid('task');
    Route::get('projects/{project}/activities', [ActivityController::class, 'indexOfProject'])->middleware('permission:project.view')->whereUuid('project');
});
