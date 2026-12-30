<?php

namespace App\Modules\Work\Presentation\Http\Controllers;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Application\Comments\CommentAccess;
use App\Modules\Work\Application\Comments\ManageComments;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use App\Modules\Work\Infrastructure\Services\CommentReader;
use App\Modules\Work\Presentation\Http\Requests\StoreCommentRequest;
use App\Modules\Work\Presentation\Http\Requests\UpdateCommentRequest;
use App\Modules\Work\Presentation\Http\Resources\CommentResource;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * @group Comments
 *
 * What people say about a task, or about a project itself, with replies one level deep. Who sees the task (`task.view`) or
 * the project (`project.view`) sees its comments. The text is Markdown; show `body_html`, which is made safe, and keep
 * `body` for editing. `@{user id}` in the text mentions a person: an active member of the project or an active `OWNER` of its
 * workspace; at most 20 people in one comment. `mentions` has their names, and `body_html` shows each as `<bdi class="mention" data-user-id="…">@Name</bdi>`.
 */
class CommentController
{
    /**
     * List the comments of a task
     *
     * Every comment that is not a reply, with the number of its replies.
     * With `filter[parent_id]` the replies to one comment instead. A deleted comment stays in the list, without its text,
     * while it has replies. Sort with `sort` (`created_at`, `-created_at`; default `created_at`, the oldest first), page
     * with `page` and `per_page` (20 by default, at most 100).
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @queryParam filter[parent_id] string Only the replies to this comment (a UUID). Example: 0198a1c2-0000-7000-8000-0000000000c0
     * @queryParam sort string Field to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Comments per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000c0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": "0198a1c2-0000-7000-8000-000000000080", "parent_id": null, "body": "Works on **iOS** now, @{0198a1c2-0000-7000-8000-000000000011}.", "body_html": "<p>Works on <strong>iOS</strong> now, <bdi class=\"mention\" data-user-id=\"0198a1c2-0000-7000-8000-000000000011\">@John Roe</bdi>.</p>", "mentions": [{"id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "John Roe"}], "author": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "attachments": [], "reply_count": 2, "created_at": "2026-12-25T00:00:00+00:00", "edited_at": null, "deleted_at": null}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.parent_id": ["The filter.parent id field must be a valid UUID."]}}}}
     */
    public function indexOfTask(Request $request, string $task, WorkPlaces $places, CommentReader $reader): JsonResponse
    {
        return $this->list($request, $places->task($request, $task), $reader);
    }

    /**
     * Comment on a task
     *
     * With `parent_id` it is a reply, for good. Needs `task.view` of the task and `comment.create`; a `VIEWER` of the project
     * only reads. Not in an archived project.
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000c0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": "0198a1c2-0000-7000-8000-000000000080", "parent_id": null, "body": "Works on **iOS** now, @{0198a1c2-0000-7000-8000-000000000011}.", "body_html": "<p>Works on <strong>iOS</strong> now, <bdi class=\"mention\" data-user-id=\"0198a1c2-0000-7000-8000-000000000011\">@John Roe</bdi>.</p>", "mentions": [{"id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "John Roe"}], "author": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "attachments": [], "reply_count": 0, "created_at": "2026-12-25T00:00:00+00:00", "edited_at": null, "deleted_at": null}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "comment_parent_invalid", "message": "A reply needs a comment of the same task or project that is not a reply itself."}}
     * @response 422 {"error": {"code": "comment_mentions_too_many", "message": "A comment can mention at most 20 people.", "details": {"max": 20}}}
     * @response 422 {"error": {"code": "comment_mention_invalid", "message": "Only active members of the project and owners of its workspace can be mentioned.", "details": {"user_ids": ["0198a1c2-0000-7000-8000-000000000011"]}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"body": ["The body field is required."]}}}}
     */
    public function storeOnTask(StoreCommentRequest $request, string $task, WorkPlaces $places, CommentAccess $access, ManageComments $comments): JsonResponse
    {
        return $this->write($request, $places->task($request, $task), $access, $comments);
    }

    /**
     * List the comments of a project
     *
     * Those on the project itself, not those on its tasks, that are not a reply, with the number of their replies.
     * With `filter[parent_id]` the replies to one comment instead. A deleted comment stays in the list, without its text,
     * while it has replies. Sort with `sort` (`created_at`, `-created_at`; default `created_at`, the oldest first), page
     * with `page` and `per_page` (20 by default, at most 100).
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @queryParam filter[parent_id] string Only the replies to this comment (a UUID). Example: 0198a1c2-0000-7000-8000-0000000000c0
     * @queryParam sort string Field to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Comments per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000c0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": null, "parent_id": null, "body": "Works on **iOS** now, @{0198a1c2-0000-7000-8000-000000000011}.", "body_html": "<p>Works on <strong>iOS</strong> now, <bdi class=\"mention\" data-user-id=\"0198a1c2-0000-7000-8000-000000000011\">@John Roe</bdi>.</p>", "mentions": [{"id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "John Roe"}], "author": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "attachments": [], "reply_count": 2, "created_at": "2026-12-25T00:00:00+00:00", "edited_at": null, "deleted_at": null}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.parent_id": ["The filter.parent id field must be a valid UUID."]}}}}
     */
    public function indexOfProject(Request $request, string $project, WorkPlaces $places, CommentReader $reader): JsonResponse
    {
        return $this->list($request, $places->project($request, $project), $reader);
    }

    /**
     * Comment on a project
     *
     * With `parent_id` it is a reply, for good. Needs `project.view` of the project and `comment.create`; a `VIEWER` of the project
     * only reads. Not in an archived project.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000c0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": null, "parent_id": null, "body": "Works on **iOS** now, @{0198a1c2-0000-7000-8000-000000000011}.", "body_html": "<p>Works on <strong>iOS</strong> now, <bdi class=\"mention\" data-user-id=\"0198a1c2-0000-7000-8000-000000000011\">@John Roe</bdi>.</p>", "mentions": [{"id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "John Roe"}], "author": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "attachments": [], "reply_count": 0, "created_at": "2026-12-25T00:00:00+00:00", "edited_at": null, "deleted_at": null}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "comment_parent_invalid", "message": "A reply needs a comment of the same task or project that is not a reply itself."}}
     * @response 422 {"error": {"code": "comment_mentions_too_many", "message": "A comment can mention at most 20 people.", "details": {"max": 20}}}
     * @response 422 {"error": {"code": "comment_mention_invalid", "message": "Only active members of the project and owners of its workspace can be mentioned.", "details": {"user_ids": ["0198a1c2-0000-7000-8000-000000000011"]}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"body": ["The body field is required."]}}}}
     */
    public function storeOnProject(StoreCommentRequest $request, string $project, WorkPlaces $places, CommentAccess $access, ManageComments $comments): JsonResponse
    {
        return $this->write($request, $places->project($request, $project), $access, $comments);
    }

    /**
     * Change a comment
     *
     * Only the person who wrote it, while they may still comment there. `edited_at` says when; the text before is not kept.
     * Not in an archived project.
     *
     * @urlParam comment string required The comment id. Example: 0198a1c2-0000-7000-8000-0000000000c0
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000c0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "task_id": "0198a1c2-0000-7000-8000-000000000080", "parent_id": null, "body": "Works on **iOS** now, @{0198a1c2-0000-7000-8000-000000000011}.", "body_html": "<p>Works on <strong>iOS</strong> now, <bdi class=\"mention\" data-user-id=\"0198a1c2-0000-7000-8000-000000000011\">@John Roe</bdi>.</p>", "mentions": [{"id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "John Roe"}], "author": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "attachments": [], "reply_count": 2, "created_at": "2026-12-25T00:00:00+00:00", "edited_at": "2026-12-25T00:05:00+00:00", "deleted_at": null}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "comment_mentions_too_many", "message": "A comment can mention at most 20 people.", "details": {"max": 20}}}
     * @response 422 {"error": {"code": "comment_mention_invalid", "message": "Only active members of the project and owners of its workspace can be mentioned.", "details": {"user_ids": ["0198a1c2-0000-7000-8000-000000000011"]}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"body": ["The body field is required."]}}}}
     */
    public function update(UpdateCommentRequest $request, string $comment, CommentAccess $access, ManageComments $comments): JsonResponse
    {
        $found = Comment::query()->findOrFail($comment);
        $place = $access->forUpdate($request, $found);

        return (new CommentResource($comments->update($place, $found, (string) $request->validated('body'))))->response();
    }

    /**
     * Delete a comment
     *
     * The person who wrote it, while they may still comment there; the project's `MANAGER`, an `OWNER` of its workspace, or
     * whoever holds `comment.moderate`, as long as they see it. Its replies stay. Not in an archived project.
     *
     * @urlParam comment string required The comment id. Example: 0198a1c2-0000-7000-8000-0000000000c0
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     */
    public function destroy(Request $request, string $comment, CommentAccess $access, ManageComments $comments): Response
    {
        $found = Comment::query()->findOrFail($comment);
        $comments->delete($access->forDelete($request, $found), $found);

        return response()->noContent();
    }

    private function list(Request $request, WorkPlace $place, CommentReader $reader): JsonResponse
    {
        Validator::make($request->query(), ['filter.parent_id' => ['sometimes', 'required', 'uuid']])->validate();

        return response()->json(ListResponse::of($reader->page($place, $request->query()), CommentResource::class));
    }

    private function write(StoreCommentRequest $request, WorkPlace $place, CommentAccess $access, ManageComments $comments): JsonResponse
    {
        $access->forCreate($request, $place);
        $comment = $comments->create($place, (string) $request->validated('body'), $request->parentId(), (string) $request->user()?->getAuthIdentifier());

        return (new CommentResource($comment))->response()->setStatusCode(201);
    }
}
