<?php

namespace App\Modules\Notification\Presentation\Http\Controllers;

use App\Modules\Notification\Application\Notifications\ManagePreferences;
use App\Modules\Notification\Application\Notifications\MarkRead;
use App\Modules\Notification\Infrastructure\Services\NotificationReader;
use App\Modules\Notification\Presentation\Http\Requests\ChangePreferenceRequest;
use App\Modules\Notification\Presentation\Http\Resources\NotificationResource;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * @group Notifications
 *
 * What the caller is told in the app, in one workspace: a task was given to them (`task_assigned`), a comment mentions them
 * (`comment_mentioned`), a task of theirs is due soon (`task_due`). Nobody reads those of somebody else. One about a task or
 * project the caller does not see any more, or that is deleted, is left out everywhere, also of the unread count. The
 * realtime event `notification.created` on the `user` channel says that there is a new one.
 */
class NotificationController
{
    /**
     * List my notifications
     *
     * `task` is the task it is about, as it is now; null for a comment on a project itself, which `project` then names.
     * Newest first. There is no page number and no total: ask for the next page with the `meta.next_cursor` of the one
     * before, until it is null. `per_page` is 20 by default, at most 100.
     *
     * @queryParam filter[unread] string Only those not read yet: `true` is the only value. Example: true
     * @queryParam cursor string The next_cursor of the page before.
     * @queryParam per_page integer Notifications per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000e0", "type": "comment_mentioned", "project_id": "0198a1c2-0000-7000-8000-000000000070", "project": null, "task": {"id": "0198a1c2-0000-7000-8000-000000000080", "code": "APP-1", "title": "Sign in with a passkey"}, "comment_id": "0198a1c2-0000-7000-8000-0000000000c0", "due_date": null, "actor": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "read_at": null, "created_at": "2026-12-30T00:00:00+00:00"}], "meta": {"per_page": 20, "next_cursor": null}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"cursor": ["The cursor is not one this list gave. Start again without it."]}}}}
     */
    public function index(Request $request, NotificationReader $reader): JsonResponse
    {
        $input = $request->query();
        Validator::make($input, ['filter.unread' => ['sometimes', 'required', 'in:true']])->validate();
        $unread = Arr::has($input, 'filter.unread');
        Arr::forget($input, 'filter.unread');

        return response()->json(ListResponse::ofCursor($reader->page($request, $input, $unread), NotificationResource::class));
    }

    /**
     * Count my unread notifications
     *
     * As many as the list has with `filter[unread]=true`.
     *
     * @response 200 {"data": {"count": 3}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     */
    public function unreadCount(Request $request, NotificationReader $reader): JsonResponse
    {
        return response()->json(['data' => ['count' => $reader->unread($request)->count()]]);
    }

    /**
     * Mark a notification as read
     *
     * Doing it again changes nothing.
     *
     * @urlParam notification string required The notification id. Example: 0198a1c2-0000-7000-8000-0000000000e0
     *
     * @response 204
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function read(Request $request, string $notification, MarkRead $mark): Response
    {
        $mark->one($request, $notification);

        return response()->noContent();
    }

    /**
     * Mark all my notifications as read
     *
     * Those the list has now, on every page of it.
     *
     * @response 204
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     */
    public function readAll(Request $request, MarkRead $mark): Response
    {
        $mark->all($request);

        return response()->noContent();
    }

    /**
     * Show what I am notified of
     *
     * Every type, with the channels that are on for the caller in this workspace. All are on until they change them.
     *
     * @response 200 {"data": [{"type": "task_assigned", "in_app": true, "by_email": true}, {"type": "comment_mentioned", "in_app": true, "by_email": false}, {"type": "task_due", "in_app": true, "by_email": true}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     */
    public function preferences(Request $request, ManagePreferences $preferences): JsonResponse
    {
        return response()->json(['data' => $preferences->list($request)]);
    }

    /**
     * Change what I am notified of
     *
     * One type at a time, for what happens from now on: the notifications there are stay. Answers with every type.
     *
     * @response 200 {"data": [{"type": "task_assigned", "in_app": true, "by_email": true}, {"type": "comment_mentioned", "in_app": true, "by_email": false}, {"type": "task_due", "in_app": true, "by_email": true}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"type": ["The selected type is invalid."]}}}}
     */
    public function changePreference(ChangePreferenceRequest $request, ManagePreferences $preferences): JsonResponse
    {
        $preferences->change($request, $request->type(), $request->changes());

        return $this->preferences($request, $preferences);
    }
}
