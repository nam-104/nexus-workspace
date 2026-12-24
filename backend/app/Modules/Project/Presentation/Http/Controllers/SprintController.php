<?php

namespace App\Modules\Project\Presentation\Http\Controllers;

use App\Modules\Project\Application\Projects\ProjectAccess;
use App\Modules\Project\Application\Sprints\ManageSprints;
use App\Modules\Project\Application\Sprints\SprintBurndown;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Sprint;
use App\Modules\Project\Presentation\Http\Requests\CompleteSprintRequest;
use App\Modules\Project\Presentation\Http\Requests\StoreSprintRequest;
use App\Modules\Project\Presentation\Http\Requests\UpdateSprintRequest;
use App\Modules\Project\Presentation\Http\Resources\SprintBurndownResource;
use App\Modules\Project\Presentation\Http\Resources\SprintResource;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @group Sprints
 *
 * The sprints of one project. A sprint goes `PLANNED` → `ACTIVE` → `COMPLETED`; one of a project runs at a time, and the
 * days of those not completed never overlap. Who sees the project (`project.view`) sees its sprints; changing them is
 * changing the project: `project.update`, and with `PARTICIPANT` scope the role `MANAGER` in the project or `OWNER` of its
 * workspace. The sprints of an archived project do not change.
 */
class SprintController
{
    /**
     * List the sprints of a project
     *
     * Archived projects too. Filter with `filter[status]`, sort with `sort` (`start_date`, `end_date`, `name`,
     * `created_at`, `-` in front for descending; default `start_date`), page with `page` and `per_page` (20 by default, at
     * most 100).
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @queryParam filter[status] string Only the sprints in this status: PLANNED, ACTIVE or COMPLETED. Example: PLANNED
     * @queryParam sort string Fields to sort by. Example: -start_date
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Sprints per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-0000000000b0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Sprint 12", "goal": "People sign in with a passkey.", "start_date": "2027-01-04", "end_date": "2027-01-17", "status": "PLANNED", "started_at": null, "completed_at": null, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.status": ["The selected filter.status is invalid."]}}}}
     */
    public function index(Request $request, Project $project, ProjectAccess $access): JsonResponse
    {
        $access->forView($request, $project);
        Validator::make($request->query(), ['filter.status' => [Rule::in(Sprint::STATUSES)]])->validate();

        $list = new ListQuery(
            sortable: ['start_date' => 'start_date', 'end_date' => 'end_date', 'name' => 'name', 'created_at' => 'created_at'],
            filterable: ['status' => 'status'],
            defaultSort: 'start_date',
        );

        return response()->json(ListResponse::of($list->paginate(Sprint::query()->where('project_id', $project->id), $request->query()), SprintResource::class));
    }

    /**
     * Create a sprint
     *
     * It starts `PLANNED`. Both days are part of the sprint, which lasts at most 90 days.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000b0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Sprint 12", "goal": "People sign in with a passkey.", "start_date": "2027-01-04", "end_date": "2027-01-17", "status": "PLANNED", "started_at": null, "completed_at": null, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "sprint_dates_overlap", "message": "Another sprint of this project that is not completed has some of these days.", "details": {"sprint_id": "0198a1c2-0000-7000-8000-0000000000b1", "start_date": "2027-01-10", "end_date": "2027-01-23"}}}
     * @response 422 {"error": {"code": "sprint_dates_invalid", "message": "A sprint ends on its first day or later, and lasts at most 90 days."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"end_date": ["The end date field is required."]}}}}
     */
    public function store(StoreSprintRequest $request, Project $project, ProjectAccess $access, ManageSprints $sprints): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return (new SprintResource($sprints->create($project, $request->sprint())))->response()->setStatusCode(201);
    }

    /**
     * Show a sprint
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam sprint string required The sprint id. Example: 0198a1c2-0000-7000-8000-0000000000b0
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000b0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Sprint 12", "goal": "People sign in with a passkey.", "start_date": "2027-01-04", "end_date": "2027-01-17", "status": "PLANNED", "started_at": null, "completed_at": null, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function show(Request $request, Project $project, string $sprint, ProjectAccess $access): JsonResponse
    {
        $access->forView($request, $project);

        return (new SprintResource($this->find($project, $sprint)))->response();
    }

    /**
     * Show the burndown of a sprint
     *
     * How many tasks the sprint had, and how many of them were still to do (not `DONE`, not `CANCELLED`), at the end of each
     * of its days, next to an ideal line that ends at 0. The days are those of the time zone named. A day before the sprint
     * started, after it was completed or still to come has null; a sprint that has not started has null everywhere. `total`
     * and `remaining` beside the days are the numbers now, or when the sprint was completed, also after its last day. All the
     * tasks of the sprint count, whichever of them the person sees.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam sprint string required The sprint id. Example: 0198a1c2-0000-7000-8000-0000000000b0
     *
     * @queryParam timezone string The time zone whose midnight ends a day, by its IANA name, an old one too; UTC when left out. Example: Asia/Ho_Chi_Minh
     *
     * @response 200 {"data": {"sprint_id": "0198a1c2-0000-7000-8000-0000000000b0", "timezone": "Asia/Ho_Chi_Minh", "total": 8, "remaining": 5, "days": [{"date": "2027-01-04", "total": 8, "remaining": 5, "ideal": 7.43}]}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"timezone": ["The timezone field must be a valid timezone."]}}}}
     */
    public function burndown(Request $request, Project $project, string $sprint, ProjectAccess $access, SprintBurndown $burndown): JsonResponse
    {
        $access->forView($request, $project);
        $timezone = Validator::make($request->query(), ['timezone' => ['sometimes', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || SprintBurndown::timezone($value) === null) {
                $fail('validation.timezone')->translate();
            }
        }]])->validate()['timezone'] ?? 'UTC';

        return (new SprintBurndownResource($burndown->of($this->find($project, $sprint), $timezone)))->response();
    }

    /**
     * Change a sprint
     *
     * Only the fields sent change. The first day of a running sprint is settled; a completed sprint does not change.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam sprint string required The sprint id. Example: 0198a1c2-0000-7000-8000-0000000000b0
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000b0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Sprint 12", "goal": "People sign in with a passkey.", "start_date": "2027-01-04", "end_date": "2027-01-17", "status": "PLANNED", "started_at": null, "completed_at": null, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "sprint_completed", "message": "This sprint is completed and does not change any more."}}
     * @response 409 {"error": {"code": "sprint_start_date_locked", "message": "This sprint has started: its first day does not change any more."}}
     * @response 409 {"error": {"code": "sprint_dates_overlap", "message": "Another sprint of this project that is not completed has some of these days.", "details": {"sprint_id": "0198a1c2-0000-7000-8000-0000000000b1", "start_date": "2027-01-10", "end_date": "2027-01-23"}}}
     * @response 422 {"error": {"code": "sprint_dates_invalid", "message": "A sprint ends on its first day or later, and lasts at most 90 days."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"name": ["The name field is required."]}}}}
     */
    public function update(UpdateSprintRequest $request, Project $project, string $sprint, ProjectAccess $access, ManageSprints $sprints): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return (new SprintResource($sprints->update($project, $sprint, $request->changes())))->response();
    }

    /**
     * Start a sprint
     *
     * One sprint of a project runs at a time. It may start before or after its first day; its days stay as they are.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam sprint string required The sprint id. Example: 0198a1c2-0000-7000-8000-0000000000b0
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000b0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Sprint 12", "goal": "People sign in with a passkey.", "start_date": "2027-01-04", "end_date": "2027-01-17", "status": "ACTIVE", "started_at": "2027-01-04T02:00:00+00:00", "completed_at": null, "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2026-12-24T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "sprint_not_planned", "message": "Only a planned sprint can be started or deleted.", "details": {"status": "COMPLETED"}}}
     * @response 409 {"error": {"code": "sprint_already_active", "message": "Another sprint of this project is running. Complete it first.", "details": {"sprint_id": "0198a1c2-0000-7000-8000-0000000000b1"}}}
     */
    public function start(Request $request, Project $project, string $sprint, ProjectAccess $access, ManageSprints $sprints): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return (new SprintResource($sprints->start($project, $sprint)))->response();
    }

    /**
     * Complete a sprint
     *
     * Only the running one, on any day. Its tasks still to do go to `target_sprint_id`, a `PLANNED` sprint of the project, or
     * to the backlog when that is null; the ones `DONE` or `CANCELLED` stay in it. No task changes its place on the board.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam sprint string required The sprint id. Example: 0198a1c2-0000-7000-8000-0000000000b0
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-0000000000b0", "project_id": "0198a1c2-0000-7000-8000-000000000070", "name": "Sprint 12", "goal": "People sign in with a passkey.", "start_date": "2027-01-04", "end_date": "2027-01-17", "status": "COMPLETED", "started_at": "2027-01-04T02:00:00+00:00", "completed_at": "2027-01-15T09:00:00+00:00", "created_at": "2026-12-24T00:00:00+00:00", "updated_at": "2027-01-15T09:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "sprint_not_active", "message": "Only a running sprint can be completed.", "details": {"status": "PLANNED"}}}
     * @response 422 {"error": {"code": "sprint_target_invalid", "message": "The tasks can only go to a planned sprint of this project."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"target_sprint_id": ["The target sprint id field must be present."]}}}}
     */
    public function complete(CompleteSprintRequest $request, Project $project, string $sprint, ProjectAccess $access, ManageSprints $sprints): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return (new SprintResource($sprints->complete($project, $sprint, $request->targetId())))->response();
    }

    /**
     * Delete a sprint
     *
     * Only a `PLANNED` one. Its tasks go back to the backlog.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam sprint string required The sprint id. Example: 0198a1c2-0000-7000-8000-0000000000b0
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 409 {"error": {"code": "sprint_not_planned", "message": "Only a planned sprint can be started or deleted.", "details": {"status": "COMPLETED"}}}
     */
    public function destroy(Request $request, Project $project, string $sprint, ProjectAccess $access, ManageSprints $sprints): Response
    {
        $access->forChange($request, 'project.update', $project);
        $sprints->delete($project, $sprint);

        return response()->noContent();
    }

    /** The sprint of this project; one of another project is a 404 like one that does not exist. */
    private function find(Project $project, string $sprint): Sprint
    {
        return Sprint::query()->where('project_id', $project->id)->whereKey($sprint)->firstOrFail();
    }
}
