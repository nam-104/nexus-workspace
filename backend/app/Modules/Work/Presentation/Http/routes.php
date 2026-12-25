<?php

use App\Modules\Work\Presentation\Http\Controllers\ActivityController;
use App\Modules\Work\Presentation\Http\Controllers\AttachmentController;
use App\Modules\Work\Presentation\Http\Controllers\CommentController;
use Illuminate\Support\Facades\Route;

// Routes of the Work module, loaded under /api/v1 by App\Providers\ModulesServiceProvider.

// The download of a file by its signed link: no sign-in and no X-Tenant-ID, so none of the middleware of the group below.
// DownloadAttachment asks everything again as the person the link was made for.
Route::get('attachments/{attachment}/download', [AttachmentController::class, 'download'])
    ->middleware(['throttle:attachment-downloads', 'signed:relative'])->whereUuid('attachment')->name('attachments.download');

// Comments of the tenant named by X-Tenant-ID: people only. Who sees the task or the project sees its comments. Deleting
// has no single permission (the writer, who runs the project, or comment.moderate): CommentAccess asks.
Route::middleware(['auth:sanctum', 'human', 'tenant'])->group(function () {
    Route::get('tasks/{task}/comments', [CommentController::class, 'indexOfTask'])->middleware('permission:task.view')->whereUuid('task');
    Route::post('tasks/{task}/comments', [CommentController::class, 'storeOnTask'])->middleware(['permission:task.view', 'permission:comment.create'])->whereUuid('task');
    Route::get('projects/{project}/comments', [CommentController::class, 'indexOfProject'])->middleware('permission:project.view')->whereUuid('project');
    Route::post('projects/{project}/comments', [CommentController::class, 'storeOnProject'])->middleware(['permission:project.view', 'permission:comment.create'])->whereUuid('project');
    Route::patch('comments/{comment}', [CommentController::class, 'update'])->middleware('permission:comment.create')->whereUuid('comment');
    Route::delete('comments/{comment}', [CommentController::class, 'destroy'])->whereUuid('comment');

    // Files: who sees the task or the project sees them. Adding one to a comment is changing it: only its writer.
    Route::get('tasks/{task}/attachments', [AttachmentController::class, 'indexOfTask'])->middleware('permission:task.view')->whereUuid('task');
    Route::get('projects/{project}/attachments', [AttachmentController::class, 'indexOfProject'])->middleware('permission:project.view')->whereUuid('project');
    Route::get('comments/{comment}/attachments', [AttachmentController::class, 'indexOfComment'])->whereUuid('comment');
    Route::middleware('throttle:attachment-uploads')->group(function () {
        Route::post('tasks/{task}/attachments', [AttachmentController::class, 'storeOnTask'])->middleware(['permission:task.view', 'permission:attachment.create'])->whereUuid('task');
        Route::post('projects/{project}/attachments', [AttachmentController::class, 'storeOnProject'])->middleware(['permission:project.view', 'permission:attachment.create'])->whereUuid('project');
        Route::post('comments/{comment}/attachments', [AttachmentController::class, 'storeOnComment'])->middleware('permission:attachment.create')->whereUuid('comment');
    });

    // One file. Deleting has no single permission (who uploaded it, who runs the project, or attachment.moderate):
    // AttachmentAccess asks.
    Route::get('attachments/{attachment}/link', [AttachmentController::class, 'link'])->whereUuid('attachment');
    Route::delete('attachments/{attachment}', [AttachmentController::class, 'destroy'])->whereUuid('attachment');

    // What was done, by whoever sees the task or the project: only read.
    Route::get('tasks/{task}/activities', [ActivityController::class, 'indexOfTask'])->middleware('permission:task.view')->whereUuid('task');
    Route::get('projects/{project}/activities', [ActivityController::class, 'indexOfProject'])->middleware('permission:project.view')->whereUuid('project');
});
