<?php

namespace App\Modules\Project\Presentation\Http\Controllers;

use App\Modules\Project\Application\Columns\ManageColumns;
use App\Modules\Project\Application\Projects\ProjectAccess;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use App\Modules\Project\Presentation\Http\Requests\DeleteProjectColumnRequest;
use App\Modules\Project\Presentation\Http\Requests\ReorderProjectColumnsRequest;
use App\Modules\Project\Presentation\Http\Requests\StoreProjectColumnRequest;
use App\Modules\Project\Presentation\Http\Requests\UpdateProjectColumnRequest;
use App\Modules\Project\Presentation\Http\Resources\ProjectColumnResource;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Project columns
 *
 * The columns of the Kanban board of one project. A new project starts with one for each status of a task; a status may
 * have several, and always keeps one. Who sees the project (`project.view`) sees its columns; changing them is changing
 * the project: `project.update`, and with `PARTICIPANT` scope the role `MANAGER` in the project or `OWNER` of its
 * workspace. The columns of an archived project do not change.
 */
class ProjectColumnController
{
    /**
     * List the columns of a project
     *
     * In the order of the board, archived projects too. A project has at most 20 columns, so one page of the default size
     * holds them all. Sort with `sort` (`position`, `name`, `-` in front for descending; default `position`).
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @queryParam sort string Fields to sort by. Example: position
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Columns per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000a0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Hoàn thành", "status": "DONE", "position": 4, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 5}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [status] is not allowed. Allowed: position, name."]}}}}
     */
    public function index(Request $request, Project $project, ProjectAccess $access): JsonResponse
    {
        $access->forView($request, $project);

        $list = new ListQuery(sortable: ['position' => 'position', 'name' => 'name'], defaultSort: 'position');

        return response()->json(ListResponse::of($list->paginate(ProjectColumn::query()->where('project_id', $project->id), $request->query()), ProjectColumnResource::class));
    }

    /**
     * Create a column
     *
     * It goes after the ones there are; put it elsewhere with the order endpoint.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000a0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Released", "status": "DONE", "position": 6, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "project_column_name_taken", "message": "Another column of this project is already called [Released]."}}
     * @response 409 {"error": {"code": "project_column_limit", "message": "A project has at most 20 columns."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"status": ["The selected status is invalid."]}}}}
     */
    public function store(StoreProjectColumnRequest $request, Project $project, ProjectAccess $access, ManageColumns $columns): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);
        $column = $columns->create($project, (string) $request->validated('name'), (string) $request->validated('status'));

        return (new ProjectColumnResource($column))->response()->setStatusCode(201);
    }

    /**
     * Rename a column
     *
     * Only the name changes: the status of a column is for good.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam column string required The column id. Example: 0198a1c2-0000-7000-8000-0000000000a0
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000a0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Shipped", "status": "DONE", "position": 6, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "project_column_name_taken", "message": "Another column of this project is already called [Released]."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"name": ["The name field is required."]}}}}
     */
    public function update(UpdateProjectColumnRequest $request, Project $project, string $column, ProjectAccess $access, ManageColumns $columns): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return (new ProjectColumnResource($columns->rename($project, $column, (string) $request->validated('name'))))->response();
    }

    /**
     * Order the columns
     *
     * Send the ids of all the columns, in their new order. When somebody added or deleted one meanwhile, the answer is
     * `project_columns_changed`: load the columns again.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000a0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Released", "status": "DONE", "position": 1, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "project_columns_changed", "message": "The columns of this project have changed. Load them again."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"column_ids": ["The column ids field is required."]}}}}
     */
    public function reorder(ReorderProjectColumnsRequest $request, Project $project, ProjectAccess $access, ManageColumns $columns): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return ProjectColumnResource::collection($columns->reorder($project, $request->columnIds()))->response();
    }

    /**
     * Delete a column
     *
     * A column that has tasks is only deleted with `target_column_id`, another column of the same status: the tasks go
     * behind the ones there, in their order. The last column of a status stays.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam column string required The column id. Example: 0198a1c2-0000-7000-8000-0000000000a0
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "project_column_not_empty", "message": "This column still has tasks. Name a column of the same status to take them."}}
     * @response 409 {"error": {"code": "project_column_last_of_status", "message": "This is the last column of its status. Every status keeps at least one."}}
     * @response 422 {"error": {"code": "project_column_target_invalid", "message": "The tasks can only go to another column of this project with the same status."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"target_column_id": ["The target column id field must be a valid UUID."]}}}}
     */
    public function destroy(DeleteProjectColumnRequest $request, Project $project, string $column, ProjectAccess $access, ManageColumns $columns): Response
    {
        $access->forChange($request, 'project.update', $project);
        $columns->delete($project, $column, $request->targetId());

        return response()->noContent();
    }
}
