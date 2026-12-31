<?php

namespace App\Modules\Project\Presentation\Http\Controllers;

use App\Modules\Project\Application\Projects\ProjectAccess;
use App\Modules\Project\Application\Tasks\TaskDetails;
use App\Modules\Project\Application\Tasks\TaskSearch;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Services\BoardReader;
use App\Modules\Project\Infrastructure\Services\ProjectBoard;
use App\Modules\Project\Infrastructure\Services\TaskReader;
use App\Modules\Project\Presentation\Http\Resources\BoardCardResource;
use App\Modules\Project\Presentation\Http\Resources\ProjectColumnResource;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Project columns
 */
class ProjectBoardController
{
    /**
     * Show the board of a project
     *
     * Every column in the order of the board, each with `total`, the number of its tasks the person sees and asked for, and
     * the first of them in their order, at most `cards_per_column`. Read the rest of a column from the task list with
     * `filter[project_id]`, `filter[column_id]`, `sort=position` and `per_page` set to `cards_per_column`, from page 2 on.
     * A card is a task without its `description`. Needs `project.view` for the project and `task.view`, whose scope decides
     * which cards there are. Filter with `filter[status]`, `filter[priority]`, `filter[assignee_id]`, `filter[created_by]`,
     * `filter[label_id]`, `filter[sprint_id]` and `filter[q]`, as in the task list; columns without a match stay, empty.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @queryParam filter[sprint_id] string Only the tasks in this sprint (a UUID), or `none` for the backlog. Example: 0198a1c2-0000-7000-8000-0000000000b0
     * @queryParam filter[status] string Only the tasks in this status: TODO, IN_PROGRESS, IN_REVIEW, DONE or CANCELLED. Example: IN_PROGRESS
     * @queryParam filter[priority] string Only the tasks of this priority: LOW, MEDIUM, HIGH or URGENT. Example: HIGH
     * @queryParam filter[assignee_id] string Only the tasks given to this user (a UUID). Example: 0198a1c2-0000-7000-8000-000000000011
     * @queryParam filter[created_by] string Only the tasks made by this user (a UUID). Example: 0198a1c2-0000-7000-8000-000000000010
     * @queryParam filter[label_id] string Only the tasks that carry this label (a UUID). Example: 0198a1c2-0000-7000-8000-000000000090
     * @queryParam filter[q] string Text to find in the title or the code, at most 100 characters. Example: passkey
     *
     * @response 200 {"data": {"cards_per_column": 50, "columns": [{"id": "0198a1c2-0000-7000-8000-0000000000a0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Đang làm", "status": "IN_PROGRESS", "position": 2, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00", "total": 1, "tasks": [{"id": "0198a1c2-0000-7000-8000-000000000080", "project_id": "0198a1c2-0000-7000-8000-000000000070", "parent_task_id": null, "number": 12, "code": "MOB-12", "title": "Sign in with a passkey", "status": "IN_PROGRESS", "sprint_id": null, "column_id": "0198a1c2-0000-7000-8000-0000000000a0", "position": 1024, "board_version": 1, "priority": "HIGH", "due_date": "2027-01-15", "assignee_id": "0198a1c2-0000-7000-8000-000000000011", "assignee_name": "Lan Tran", "labels": [{"id": "0198a1c2-0000-7000-8000-000000000090", "name": "bug", "color": "#D93F0B"}], "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-23T00:00:00+00:00", "updated_at": "2026-12-23T00:00:00+00:00", "abilities": {"update": true, "delete": true}}]}]}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.status": ["The selected filter.status is invalid."]}}}}
     */
    public function show(Request $request, Project $project, ProjectAccess $access, DataScopeFilter $scope, TaskReader $reader, TaskSearch $search, BoardReader $board, ProjectBoard $columns, TaskDetails $details): JsonResponse
    {
        $access->forView($request, $project);

        $query = $reader->query()->where('tasks.project_id', $project->id);
        $input = $search->apply($query, $request);
        $scope->apply($query, $request, 'task.view', ScopeColumns::tasks());
        TaskSearch::board()->apply($query, $input);

        $cards = $board->cards($query);
        $details->tell($request, $cards->all());
        $byColumn = $cards->groupBy('column_id');

        return response()->json(['data' => [
            'cards_per_column' => BoardReader::CARDS,
            'columns' => $columns->columns($project->id)->map(function (ProjectColumn $column) use ($byColumn): array {
                $tasks = $byColumn->get($column->id);

                return [
                    ...(new ProjectColumnResource($column))->resolve(),
                    'total' => (int) $tasks?->first()?->getAttribute('column_total'),
                    'tasks' => $tasks === null ? [] : $tasks->map(fn (Task $task) => (new BoardCardResource($task))->resolve())->all(),
                ];
            })->all(),
        ]]);
    }
}
