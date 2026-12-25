<?php

namespace App\Modules\Work\Presentation\Http\Controllers;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Infrastructure\Services\ActivityReader;
use App\Modules\Work\Presentation\Http\Resources\ActivityResource;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @group Activities
 *
 * What was done in a project, and to a task of it: who, when, and what changed (`old`, `new`). Who sees the task
 * (`task.view`) or the project (`project.view`) reads them; nobody changes or removes them. `action` is the kind of the
 * subject and what happened (`task.moved`). `people` names the users that `old` and `new` give by id. Descriptions, sprint
 * goals and comment texts are not kept, only that they changed. `task` is the task of the entry, with its code and title
 * as they are now, also when it is deleted; null for what was done to the project itself.
 */
class ActivityController
{
    /**
     * List the activities of a task
     *
     * Everything done to the task and its comments, also by actions on many tasks at once.
     * Newest first. There is no page number and no total: ask for the next page with the `meta.next_cursor` of the one
     * before, until it is null. `per_page` is 20 by default, at most 100.
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @queryParam filter[subject] string Only what was done to this kind: project, column, label, sprint, task, comment or attachment. Example: task
     * @queryParam cursor string The next_cursor of the page before.
     * @queryParam per_page integer Activities per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000d0", "action": "task.updated", "subject": {"type": "task", "id": "0198a1c2-0000-7000-8000-000000000080"}, "task_id": "0198a1c2-0000-7000-8000-000000000080", "task": {"id": "0198a1c2-0000-7000-8000-000000000080", "code": "APP-1", "title": "Sign in with a passkey"}, "actor": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "old": {"assignee_id": null}, "new": {"assignee_id": "0198a1c2-0000-7000-8000-000000000011"}, "people": [{"id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "John Roe"}], "occurred_at": "2026-12-25T00:00:00+00:00"}], "meta": {"per_page": 20, "next_cursor": null}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"cursor": ["The cursor is not one this list gave. Start again without it."]}}}}
     */
    public function indexOfTask(Request $request, string $task, WorkPlaces $places, ActivityReader $reader): JsonResponse
    {
        return $this->list($request, $places->task($request, $task), $reader);
    }

    /**
     * List the activities of a project
     *
     * What was done in the project and to its tasks; an action on many tasks at once is one entry. Entries of tasks the person's `task.view` scope does not reach are left out.
     * Newest first. There is no page number and no total: ask for the next page with the `meta.next_cursor` of the one
     * before, until it is null. `per_page` is 20 by default, at most 100.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @queryParam filter[subject] string Only what was done to this kind: project, column, label, sprint, task, comment or attachment. Example: task
     * @queryParam cursor string The next_cursor of the page before.
     * @queryParam per_page integer Activities per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000d0", "action": "task.updated", "subject": {"type": "task", "id": "0198a1c2-0000-7000-8000-000000000080"}, "task_id": "0198a1c2-0000-7000-8000-000000000080", "task": {"id": "0198a1c2-0000-7000-8000-000000000080", "code": "APP-1", "title": "Sign in with a passkey"}, "actor": {"id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Jane Doe"}, "old": {"assignee_id": null}, "new": {"assignee_id": "0198a1c2-0000-7000-8000-000000000011"}, "people": [{"id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "John Roe"}], "occurred_at": "2026-12-25T00:00:00+00:00"}], "meta": {"per_page": 20, "next_cursor": null}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"cursor": ["The cursor is not one this list gave. Start again without it."]}}}}
     */
    public function indexOfProject(Request $request, string $project, WorkPlaces $places, ActivityReader $reader): JsonResponse
    {
        return $this->list($request, $places->project($request, $project), $reader);
    }

    private function list(Request $request, WorkPlace $place, ActivityReader $reader): JsonResponse
    {
        Validator::make($request->query(), ['filter.subject' => ['sometimes', 'required', 'string', Rule::in(array_keys(ActivityReader::SUBJECTS))]])->validate();

        return response()->json(ListResponse::ofCursor($reader->page($request, $place, $request->query()), ActivityResource::class));
    }
}
