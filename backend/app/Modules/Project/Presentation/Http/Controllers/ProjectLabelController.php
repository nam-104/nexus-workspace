<?php

namespace App\Modules\Project\Presentation\Http\Controllers;

use App\Modules\Project\Application\Labels\ManageLabels;
use App\Modules\Project\Application\Projects\ProjectAccess;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectLabel;
use App\Modules\Project\Presentation\Http\Requests\StoreProjectLabelRequest;
use App\Modules\Project\Presentation\Http\Requests\UpdateProjectLabelRequest;
use App\Modules\Project\Presentation\Http\Resources\ProjectLabelResource;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Project labels
 *
 * The labels of one project, which its tasks can carry (`label_ids` of a task). Who sees the project (`project.view`)
 * sees its labels; changing them is changing the project: `project.update`, and with `PARTICIPANT` scope the role
 * `MANAGER` in the project or `OWNER` of its workspace. The labels of an archived project do not change.
 */
class ProjectLabelController
{
    /**
     * List the labels of a project
     *
     * Archived projects can be looked at too. Sort with `sort` (`name`, `created_at`, `-` in front for descending;
     * default `name`), page with `page` and `per_page` (20 by default, at most 100).
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @queryParam sort string Fields to sort by. Example: name
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Labels per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000090", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "bug", "color": "#D93F0B", "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [color] is not allowed. Allowed: name, created_at."]}}}}
     */
    public function index(Request $request, Project $project, ProjectAccess $access): JsonResponse
    {
        $access->forView($request, $project);

        $list = new ListQuery(sortable: ['name' => 'name', 'created_at' => 'created_at'], defaultSort: 'name');

        return response()->json(ListResponse::of($list->paginate(ProjectLabel::query()->where('project_id', $project->id), $request->query()), ProjectLabelResource::class));
    }

    /**
     * Create a label
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000090", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "bug", "color": "#D93F0B", "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "project_label_name_taken", "message": "Another label of this project is already called [bug]."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"color": ["The color field format is invalid."]}}}}
     */
    public function store(StoreProjectLabelRequest $request, Project $project, ProjectAccess $access, ManageLabels $labels): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);
        $label = $labels->create($project, (string) $request->validated('name'), (string) $request->validated('color'));

        return (new ProjectLabelResource($label))->response()->setStatusCode(201);
    }

    /**
     * Change a label
     *
     * Only the fields sent. The tasks that carry the label show the new name and color.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam label string required The label id. Example: 0198a1c2-0000-7000-8000-000000000090
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000090", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "defect", "color": "#0E8A16", "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "project_label_name_taken", "message": "Another label of this project is already called [bug]."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"color": ["The color field format is invalid."]}}}}
     */
    public function update(UpdateProjectLabelRequest $request, Project $project, string $label, ProjectAccess $access, ManageLabels $labels): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return (new ProjectLabelResource($labels->update($project, $label, $request->changes())))->response();
    }

    /**
     * Delete a label
     *
     * For good, and it comes off every task that carries it.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam label string required The label id. Example: 0198a1c2-0000-7000-8000-000000000090
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     */
    public function destroy(Request $request, Project $project, string $label, ProjectAccess $access, ManageLabels $labels): Response
    {
        $access->forChange($request, 'project.update', $project);
        $labels->delete($project, $label);

        return response()->noContent();
    }
}
