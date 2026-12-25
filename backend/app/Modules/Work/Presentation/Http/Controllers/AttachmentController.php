<?php

namespace App\Modules\Work\Presentation\Http\Controllers;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Application\Attachments\AttachmentAccess;
use App\Modules\Work\Application\Attachments\AttachmentLinks;
use App\Modules\Work\Application\Attachments\DeleteAttachment;
use App\Modules\Work\Application\Attachments\DownloadAttachment;
use App\Modules\Work\Application\Attachments\ManageAttachments;
use App\Modules\Work\Application\Comments\CommentAccess;
use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use App\Modules\Work\Infrastructure\Services\AttachmentReader;
use App\Modules\Work\Presentation\Http\Requests\StoreAttachmentRequest;
use App\Modules\Work\Presentation\Http\Resources\AttachmentResource;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @group Attachments
 *
 * Files on a task, on a project itself, or on a comment of either. Who sees the task (`task.view`) or the project
 * (`project.view`) sees its files. `file_name` is what the person called the file: show it as text.
 */
class AttachmentController
{
    /**
     * List the files of a task
     *
     * Those of the task and those of its comments (`comment_id` says which). Who sees the task sees them.
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @queryParam sort string Field to sort by (`created_at`, `-created_at`; default the oldest first). Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Files per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000d0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": "0198a1c2-0000-7000-8000-000000000080", "comment_id": null, "file_name": "Report.pdf", "mime_type": "application/pdf", "size_bytes": 48213, "uploaded_by": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "created_at": "2026-12-25T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["The sort field is not supported."]}}}}
     */
    public function indexOfTask(Request $request, string $task, WorkPlaces $places, AttachmentReader $reader): JsonResponse
    {
        return $this->list($request, $places->task($request, $task), $reader);
    }

    /**
     * Attach a file to a task
     *
     * Needs `task.view` of the task and `attachment.create`; a `VIEWER` of the project only reads. Sent as `multipart/form-data`. Not in an archived project; 30 uploads a minute for one person.
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000d0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": "0198a1c2-0000-7000-8000-000000000080", "comment_id": null, "file_name": "Report.pdf", "mime_type": "application/pdf", "size_bytes": 48213, "uploaded_by": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "created_at": "2026-12-25T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "attachment_type_not_allowed", "message": "Only PNG, JPEG, GIF, WebP, PDF, text, CSV and Office files without macros can be attached, and the content must match the extension."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"file": ["The file field is required."]}}}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function storeOnTask(StoreAttachmentRequest $request, string $task, WorkPlaces $places, AttachmentAccess $access, ManageAttachments $attachments): JsonResponse
    {
        $place = $places->task($request, $task);
        $access->forUpload($request, $place);

        return $this->write($request, $place, null, $attachments);
    }

    /**
     * List the files of a project
     *
     * Those of the project itself and of its comments, not those on its tasks.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @queryParam sort string Field to sort by (`created_at`, `-created_at`; default the oldest first). Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Files per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000d0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": null, "comment_id": null, "file_name": "Report.pdf", "mime_type": "application/pdf", "size_bytes": 48213, "uploaded_by": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "created_at": "2026-12-25T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["The sort field is not supported."]}}}}
     */
    public function indexOfProject(Request $request, string $project, WorkPlaces $places, AttachmentReader $reader): JsonResponse
    {
        return $this->list($request, $places->project($request, $project), $reader);
    }

    /**
     * Attach a file to a project
     *
     * Needs `project.view` of the project and `attachment.create`; a `VIEWER` of the project only reads. Sent as `multipart/form-data`. Not in an archived project; 30 uploads a minute for one person.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000d0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": null, "comment_id": null, "file_name": "Report.pdf", "mime_type": "application/pdf", "size_bytes": 48213, "uploaded_by": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "created_at": "2026-12-25T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "attachment_type_not_allowed", "message": "Only PNG, JPEG, GIF, WebP, PDF, text, CSV and Office files without macros can be attached, and the content must match the extension."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"file": ["The file field is required."]}}}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function storeOnProject(StoreAttachmentRequest $request, string $project, WorkPlaces $places, AttachmentAccess $access, ManageAttachments $attachments): JsonResponse
    {
        $place = $places->project($request, $project);
        $access->forUpload($request, $place);

        return $this->write($request, $place, null, $attachments);
    }

    /**
     * List the files of a comment
     *
     * The same as `attachments` of the comment, in pages.
     *
     * @urlParam comment string required The comment id. Example: 0198a1c2-0000-7000-8000-0000000000c0
     *
     * @queryParam sort string Field to sort by (`created_at`, `-created_at`; default the oldest first). Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Files per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000d0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": "0198a1c2-0000-7000-8000-000000000080", "comment_id": "0198a1c2-0000-7000-8000-0000000000c0", "file_name": "Report.pdf", "mime_type": "application/pdf", "size_bytes": 48213, "uploaded_by": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "created_at": "2026-12-25T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["The sort field is not supported."]}}}}
     */
    public function indexOfComment(Request $request, string $comment, CommentAccess $access, AttachmentReader $reader): JsonResponse
    {
        $found = Comment::query()->findOrFail($comment);

        return $this->list($request, $access->forRead($request, $found), $reader, $found->id);
    }

    /**
     * Attach a file to a comment
     *
     * Only the person who wrote the comment, while they may still comment there; needs `attachment.create`. Sent as `multipart/form-data`. Not in an archived project; 30 uploads a minute for one person.
     *
     * @urlParam comment string required The comment id. Example: 0198a1c2-0000-7000-8000-0000000000c0
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000d0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": "0198a1c2-0000-7000-8000-000000000080", "comment_id": "0198a1c2-0000-7000-8000-0000000000c0", "file_name": "Report.pdf", "mime_type": "application/pdf", "size_bytes": 48213, "uploaded_by": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "created_at": "2026-12-25T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "attachment_type_not_allowed", "message": "Only PNG, JPEG, GIF, WebP, PDF, text, CSV and Office files without macros can be attached, and the content must match the extension."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"file": ["The file field is required."]}}}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function storeOnComment(StoreAttachmentRequest $request, string $comment, CommentAccess $access, ManageAttachments $attachments): JsonResponse
    {
        $found = Comment::query()->findOrFail($comment);

        return $this->write($request, $access->forUpdate($request, $found), $found, $attachments);
    }

    /**
     * Get a download link
     *
     * An address the file is downloaded from without signing in, for 5 minutes. Who sees the task or the project may ask.
     * Ask when the person wants the file, and do not keep or share it: whoever has it can download until it expires. What
     * the person may see is asked again when it is used.
     *
     * @urlParam attachment string required The attachment id. Example: 0198a1c2-0000-7000-8000-0000000000d0
     *
     * @response 200 {"data": {"url": "https://api.example.com/api/v1/attachments/0198a1c2-0000-7000-8000-0000000000d0/download?expires=1798156800&tenant=0198a1c2-0000-7000-8000-000000000001&user=0198a1c2-0000-7000-8000-000000000010&signature=0f3c", "expires_at": "2026-12-25T00:05:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function link(Request $request, string $attachment, AttachmentReader $reader, AttachmentAccess $access, AttachmentLinks $links): JsonResponse
    {
        $found = $reader->find($attachment) ?? throw (new ModelNotFoundException)->setModel(Attachment::class);
        $access->forView($request, $found);
        $link = $links->make($found, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => ['url' => $link['url'], 'expires_at' => $link['expires_at']->toIso8601String()]])
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * Download a file
     *
     * The `url` of a download link, used as it is: no token and no `X-Tenant-ID`. Always sent to be saved
     * (`Content-Disposition: attachment`), never to be shown in the browser. 60 downloads a minute from one address.
     *
     * @unauthenticated
     *
     * @urlParam attachment string required The attachment id. Example: 0198a1c2-0000-7000-8000-0000000000d0
     *
     * @queryParam expires integer required Part of the link. Example: 1798156800
     * @queryParam tenant string required Part of the link. Example: 0198a1c2-0000-7000-8000-000000000001
     * @queryParam user string required Part of the link. Example: 0198a1c2-0000-7000-8000-000000000010
     * @queryParam signature string required Part of the link. Example: 0f3c
     *
     * @response 200 scenario="The file" <<binary>>
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function download(Request $request, string $attachment, DownloadAttachment $download): StreamedResponse
    {
        $file = $download->fetch($request, (string) $request->query('tenant'), (string) $request->query('user'), $attachment);

        return response()->streamDownload(function () use ($file): void {
            echo $file['contents'];
        }, $file['name'], [
            'Content-Type' => $file['mime_type'],
            'Content-Length' => (string) strlen($file['contents']),
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Delete a file
     *
     * Who uploaded it, while they may still attach there; the project's `MANAGER`, an `OWNER` of its workspace, or whoever
     * holds `attachment.moderate`, as long as they see it. The file is removed from the disk. Not in an archived project.
     *
     * @urlParam attachment string required The attachment id. Example: 0198a1c2-0000-7000-8000-0000000000d0
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     */
    public function destroy(Request $request, string $attachment, AttachmentReader $reader, AttachmentAccess $access, DeleteAttachment $delete): Response
    {
        $found = $reader->find($attachment) ?? throw (new ModelNotFoundException)->setModel(Attachment::class);
        $delete->delete($access->forDelete($request, $found), $found);

        return response()->noContent();
    }

    private function list(Request $request, WorkPlace $place, AttachmentReader $reader, ?string $commentId = null): JsonResponse
    {
        return response()->json(ListResponse::of($reader->page($place, $request->query(), $commentId), AttachmentResource::class));
    }

    private function write(StoreAttachmentRequest $request, WorkPlace $place, ?Comment $comment, ManageAttachments $attachments): JsonResponse
    {
        $file = $attachments->upload($place, $comment, $request->upload(), (string) $request->user()?->getAuthIdentifier());

        return (new AttachmentResource($file))->response()->setStatusCode(201);
    }
}
