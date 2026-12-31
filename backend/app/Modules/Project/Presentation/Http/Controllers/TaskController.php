<?php

namespace App\Modules\Project\Presentation\Http\Controllers;

use App\Modules\Project\Application\Tasks\ManageTasks;
use App\Modules\Project\Application\Tasks\MoveTask;
use App\Modules\Project\Application\Tasks\TaskAccess;
use App\Modules\Project\Application\Tasks\TaskDetails;
use App\Modules\Project\Application\Tasks\TaskSearch;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Services\TaskReader;
use App\Modules\Project\Presentation\Http\Requests\ChangeTaskStatusRequest;
use App\Modules\Project\Presentation\Http\Requests\MoveTaskRequest;
use App\Modules\Project\Presentation\Http\Requests\StoreTaskRequest;
use App\Modules\Project\Presentation\Http\Requests\UpdateTaskRequest;
use App\Modules\Project\Presentation\Http\Resources\TaskResource;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Tasks
 *
 * Tasks of the tenant named by `X-Tenant-ID`, each in one project, with a code made of the project's code and a number
 * (`MOB-12`). Every endpoint needs a signed-in person with the matching `task.*` permission; which tasks the person
 * reaches depends on the scope of that permission: `TENANT` all of them, `PARTICIPANT` the tasks of the projects they
 * reach (as for `project.*`), `OWN` the tasks among those that they made or are given. Below `TENANT` the role counts as
 * well: a project's `VIEWER` only looks; a `MEMBER` creates tasks and changes any task of the project but deletes only
 * the ones they made; the `MANAGER` and an `OWNER` of the workspace may do everything. The tasks of an archived project
 * are read-only; those of a deleted project are gone.
 *
 * `abilities` says what the person who asks may do with the task as it is now: `update` (its fields, status, place on the
 * board, sprint, assignee and labels) and `delete`.
 */
class TaskController
{
    public function __construct(private readonly TaskDetails $details) {}

    /**
     * List the tasks
     *
     * Only the tasks the person's `task.view` scope reaches. Filter with `filter[project_id]`, `filter[status]`,
     * `filter[priority]`, `filter[assignee_id]`, `filter[created_by]`, `filter[parent_task_id]` (the subtasks of a task) or
     * `filter[label_id]` (the tasks that carry a label) or `filter[column_id]` (the cards of a column of the board: send
     * `filter[project_id]` with it, and `sort=position` for their order) or `filter[sprint_id]` (the tasks of a sprint, `none`
     * for those in the backlog), exact match all, and search the title and the code
     * with `filter[q]` (any part, letter case ignored); a filter only narrows, it never reaches beyond the scope. Sort with
     * `sort` (`position`, `number`, `title`, `status`, `due_date`, `created_at`, `updated_at`, `-` in front for descending; default
     * `-created_at`), page with `page` and `per_page` (20 by default, at most 100).
     *
     * @queryParam filter[project_id] string Only the tasks of this project (a UUID). Example: 0198a1c2-0000-7000-8000-000000000070
     * @queryParam filter[column_id] string Only the tasks in this column of the board (a UUID). Example: 0198a1c2-0000-7000-8000-0000000000a0
     * @queryParam filter[sprint_id] string Only the tasks in this sprint (a UUID), or `none` for the backlog. Example: 0198a1c2-0000-7000-8000-0000000000b0
     * @queryParam filter[status] string Only the tasks in this status: TODO, IN_PROGRESS, IN_REVIEW, DONE or CANCELLED. Example: IN_PROGRESS
     * @queryParam filter[priority] string Only the tasks of this priority: LOW, MEDIUM, HIGH or URGENT. Example: HIGH
     * @queryParam filter[assignee_id] string Only the tasks given to this user (a UUID). Example: 0198a1c2-0000-7000-8000-000000000011
     * @queryParam filter[created_by] string Only the tasks made by this user (a UUID). Example: 0198a1c2-0000-7000-8000-000000000010
     * @queryParam filter[parent_task_id] string Only the subtasks of this task (a UUID). Example: 0198a1c2-0000-7000-8000-000000000081
     * @queryParam filter[label_id] string Only the tasks that carry this label (a UUID). Example: 0198a1c2-0000-7000-8000-000000000090
     * @queryParam filter[q] string Text to find in the title or the code, at most 100 characters. Example: passkey
     * @queryParam sort string Fields to sort by. Example: -due_date
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Tasks per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000080", "project_id": "0198a1c2-0000-7000-8000-000000000070", "parent_task_id": null, "number": 12, "code": "MOB-12", "title": "Sign in with a passkey", "description": null, "status": "IN_PROGRESS", "sprint_id": null, "column_id": "0198a1c2-0000-7000-8000-0000000000a0", "position": 1024, "board_version": 1, "priority": "HIGH", "due_date": "2027-01-15", "assignee_id": "0198a1c2-0000-7000-8000-000000000011", "assignee_name": "Lan Tran", "labels": [{"id": "0198a1c2-0000-7000-8000-000000000090", "name": "bug", "color": "#D93F0B"}], "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-23T00:00:00+00:00", "updated_at": "2026-12-23T00:00:00+00:00", "abilities": {"update": true, "delete": true}}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.status": ["The selected filter.status is invalid."]}}}}
     */
    public function index(Request $request, DataScopeFilter $scope, TaskReader $reader, TaskSearch $search): JsonResponse
    {
        $query = $reader->query();
        $input = $search->apply($query, $request);
        $scope->apply($query, $request, 'task.view', ScopeColumns::tasks());

        $page = TaskSearch::listing()->paginate($query, $input);
        /** @var list<Task> $tasks */
        $tasks = $page->items();
        $this->details->tell($request, $tasks);

        return response()->json(ListResponse::of($page, TaskResource::class));
    }

    /**
     * Create a task
     *
     * The task starts `TODO` with the next number of its project. Not in an archived project. Below `TENANT` scope the
     * person must be the project's `MANAGER` or a `MEMBER` of it, or an `OWNER` of its workspace. With `parent_task_id` it is
     * a subtask, for good: the parent must be a task of the same project that the person sees and that is no subtask
     * itself. The labels must be labels of the project, and the sprint one of the project that is not completed.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000080", "project_id": "0198a1c2-0000-7000-8000-000000000070", "parent_task_id": null, "number": 12, "code": "MOB-12", "title": "Sign in with a passkey", "description": null, "status": "TODO", "sprint_id": null, "column_id": "0198a1c2-0000-7000-8000-0000000000a0", "position": 1024, "board_version": 1, "priority": "MEDIUM", "due_date": null, "assignee_id": null, "assignee_name": null, "labels": [{"id": "0198a1c2-0000-7000-8000-000000000090", "name": "bug", "color": "#D93F0B"}], "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-23T00:00:00+00:00", "updated_at": "2026-12-23T00:00:00+00:00", "abilities": {"update": true, "delete": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "sprint_completed", "message": "This sprint is completed and takes no more tasks."}}
     * @response 422 {"error": {"code": "project_not_found", "message": "The project does not exist."}}
     * @response 422 {"error": {"code": "task_assignee_invalid", "message": "Tasks can only be given to an active manager or member of the project."}}
     * @response 422 {"error": {"code": "task_parent_invalid", "message": "A subtask needs a parent task of the same project that is not a subtask itself."}}
     * @response 422 {"error": {"code": "task_label_invalid", "message": "A task only takes labels of its own project."}}
     * @response 422 {"error": {"code": "task_sprint_invalid", "message": "A task can only be in a sprint of its own project."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"title": ["The title field is required."]}}}}
     */
    public function store(StoreTaskRequest $request, TaskAccess $access, ManageTasks $tasks): JsonResponse
    {
        $project = $access->forCreate($request, (string) $request->validated('project_id'));

        $parent = $request->parentId();
        if ($parent !== null) {
            $access->forParent($request, $parent);
        }

        $assignee = $request->validated('assignee_id');
        $task = $tasks->create($project, $request->fields(), is_string($assignee) ? $assignee : null, (string) $request->user()?->getAuthIdentifier(), $parent, $request->labelIds(), $request->sprintId());

        return $this->answer($request, $task)->setStatusCode(201);
    }

    /**
     * Show a task
     *
     * The task must lie in the scope of the person's `task.view`.
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000080", "project_id": "0198a1c2-0000-7000-8000-000000000070", "parent_task_id": null, "number": 12, "code": "MOB-12", "title": "Sign in with a passkey", "description": null, "status": "TODO", "sprint_id": null, "column_id": "0198a1c2-0000-7000-8000-0000000000a0", "position": 1024, "board_version": 1, "priority": "MEDIUM", "due_date": null, "assignee_id": null, "assignee_name": null, "labels": [{"id": "0198a1c2-0000-7000-8000-000000000090", "name": "bug", "color": "#D93F0B"}], "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-23T00:00:00+00:00", "updated_at": "2026-12-23T00:00:00+00:00", "abilities": {"update": true, "delete": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function show(Request $request, string $task, TaskReader $reader, TaskAccess $access): JsonResponse
    {
        $found = $this->find($reader, $task);
        $access->forView($request, $found);

        return $this->answer($request, $found);
    }

    /**
     * Change a task
     *
     * Only the fields sent; send `description`, `due_date`, `assignee_id` or `sprint_id` (the backlog) as null to clear it. `label_ids` is the whole set
     * of labels the task is to have (an empty list takes them all off). The project, the parent, the code and the number
     * never change, and the status has its own endpoint. The assignee must be an active `MANAGER` or `MEMBER`
     * of the project. Not in an archived project. Below `TENANT` scope the person must be the project's `MANAGER` or a
     * `MEMBER` of it, or an `OWNER` of its workspace.
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000080", "project_id": "0198a1c2-0000-7000-8000-000000000070", "parent_task_id": null, "number": 12, "code": "MOB-12", "title": "Sign in with a passkey", "description": null, "status": "TODO", "sprint_id": null, "column_id": "0198a1c2-0000-7000-8000-0000000000a0", "position": 1024, "board_version": 1, "priority": "URGENT", "due_date": "2027-01-20", "assignee_id": "0198a1c2-0000-7000-8000-000000000011", "assignee_name": "Lan Tran", "labels": [{"id": "0198a1c2-0000-7000-8000-000000000090", "name": "bug", "color": "#D93F0B"}], "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-23T00:00:00+00:00", "updated_at": "2026-12-23T00:00:00+00:00", "abilities": {"update": true, "delete": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "sprint_completed", "message": "This sprint is completed and takes no more tasks."}}
     * @response 422 {"error": {"code": "task_assignee_invalid", "message": "Tasks can only be given to an active manager or member of the project."}}
     * @response 422 {"error": {"code": "task_label_invalid", "message": "A task only takes labels of its own project."}}
     * @response 422 {"error": {"code": "task_sprint_invalid", "message": "A task can only be in a sprint of its own project."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"status": ["The status field is prohibited."]}}}}
     */
    public function update(UpdateTaskRequest $request, string $task, TaskReader $reader, TaskAccess $access, ManageTasks $tasks): JsonResponse
    {
        $found = $this->find($reader, $task);
        $access->forUpdate($request, $found);

        return $this->answer($request, $tasks->update($found, $request->changes()));
    }

    /**
     * Move a task to another status
     *
     * Any of `TODO`, `IN_PROGRESS`, `IN_REVIEW`, `DONE` and `CANCELLED`, from any other; the same status changes nothing.
     * On the board the task goes to the end of the first column of the status.
     * Needs `task.update`, with the same reach as changing the task.
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000080", "project_id": "0198a1c2-0000-7000-8000-000000000070", "parent_task_id": null, "number": 12, "code": "MOB-12", "title": "Sign in with a passkey", "description": null, "status": "IN_PROGRESS", "sprint_id": null, "column_id": "0198a1c2-0000-7000-8000-0000000000a0", "position": 1024, "board_version": 1, "priority": "MEDIUM", "due_date": null, "assignee_id": null, "assignee_name": null, "labels": [{"id": "0198a1c2-0000-7000-8000-000000000090", "name": "bug", "color": "#D93F0B"}], "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-23T00:00:00+00:00", "updated_at": "2026-12-23T00:00:00+00:00", "abilities": {"update": true, "delete": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"status": ["The selected status is invalid."]}}}}
     */
    public function changeStatus(ChangeTaskStatusRequest $request, string $task, TaskReader $reader, TaskAccess $access, ManageTasks $tasks): JsonResponse
    {
        $found = $this->find($reader, $task);
        $access->forUpdate($request, $found);

        return $this->answer($request, $tasks->changeStatus($found, (string) $request->validated('status')));
    }

    /**
     * Move a task on the board
     *
     * Puts the task in a column of its project, right after `after_task_id` or on top, and gives it the status of the column.
     * Send the `board_version` the task had when the board was loaded: when the task has been moved since, or the other task
     * is not in that column any more, the answer is `task_move_conflict` and the board has to be loaded again. The other task
     * must be one the person sees. The `position` of other tasks of the column may change with a move, their order does not.
     * Needs `task.update`, with the same reach as changing the task.
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000080", "project_id": "0198a1c2-0000-7000-8000-000000000070", "parent_task_id": null, "number": 12, "code": "MOB-12", "title": "Sign in with a passkey", "description": null, "status": "IN_PROGRESS", "sprint_id": null, "column_id": "0198a1c2-0000-7000-8000-0000000000a0", "position": 1024, "board_version": 2, "priority": "MEDIUM", "due_date": null, "assignee_id": null, "assignee_name": null, "labels": [{"id": "0198a1c2-0000-7000-8000-000000000090", "name": "bug", "color": "#D93F0B"}], "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-23T00:00:00+00:00", "updated_at": "2026-12-23T00:00:00+00:00", "abilities": {"update": true, "delete": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "task_move_conflict", "message": "The board has changed since it was loaded. Load it again."}}
     * @response 422 {"error": {"code": "task_column_invalid", "message": "A task can only be moved to a column of its own project."}}
     * @response 422 {"error": {"code": "task_anchor_invalid", "message": "The task to put it after does not exist."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"column_id": ["The column id field is required."]}}}}
     */
    public function move(MoveTaskRequest $request, string $task, TaskReader $reader, TaskAccess $access, MoveTask $move): JsonResponse
    {
        $found = $this->find($reader, $task);
        $access->forUpdate($request, $found);

        $after = $request->afterId();
        if ($after !== null) {
            $access->forAnchor($request, $after);
        }

        return $this->answer($request, $move->move($found, (string) $request->validated('column_id'), $after, $request->integer('board_version')));
    }

    /**
     * Delete a task
     *
     * Soft delete; its number is never given again. Not while it has subtasks, and not in an archived project. Below
     * `TENANT` scope the person must be the project's `MANAGER` or an `OWNER` of its workspace, or a `MEMBER` who made it.
     *
     * @urlParam task string required The task id. Example: 0198a1c2-0000-7000-8000-000000000080
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "task_has_subtasks", "message": "This task still has subtasks. Delete them first."}}
     */
    public function destroy(Request $request, string $task, TaskReader $reader, TaskAccess $access, ManageTasks $tasks): Response
    {
        $found = $this->find($reader, $task);
        $access->forDelete($request, $found);
        $tasks->delete($found);

        return response()->noContent();
    }

    private function answer(Request $request, Task $task): JsonResponse
    {
        $this->details->tell($request, [$task]);

        return (new TaskResource($task))->response();
    }

    private function find(TaskReader $reader, string $id): Task
    {
        return $reader->find($id) ?? throw (new ModelNotFoundException)->setModel(Task::class);
    }
}
