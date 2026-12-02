<?php

namespace App\Modules\Organization\Presentation\Http\Controllers;

use App\Modules\Organization\Application\Teams\ManageTeams;
use App\Modules\Organization\Application\Teams\TeamAccess;
use App\Modules\Organization\Infrastructure\Persistence\Models\Team;
use App\Modules\Organization\Infrastructure\Persistence\Models\TeamMember;
use App\Modules\Organization\Presentation\Http\Requests\AddTeamMemberRequest;
use App\Modules\Organization\Presentation\Http\Requests\StoreTeamRequest;
use App\Modules\Organization\Presentation\Http\Requests\UpdateTeamRequest;
use App\Modules\Organization\Presentation\Http\Resources\TeamMemberResource;
use App\Modules\Organization\Presentation\Http\Resources\TeamResource;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\EmployeeDirectory;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * @group Teams
 *
 * Teams of the workspace named by `X-Tenant-ID`. A team belongs to one department for good, and people of any
 * department can be in it. Every endpoint needs a signed-in person with the matching `team.*` permission; which teams the
 * person reaches depends on the scope of that permission: `TENANT` all of them, `DEPARTMENT` the teams of their own
 * department and of every department below it, `TEAM` the teams they are in. A person who is not linked to an employee
 * reaches none with `TEAM` and `DEPARTMENT`.
 */
class TeamController
{
    /**
     * List the teams
     *
     * Only the teams the person's `team.view` scope reaches. Filter with `filter[department_id]` or `filter[name]`
     * (exact match; a filter only narrows, it never reaches beyond the scope), sort with `sort` (`name`, `created_at`, `-`
     * in front for descending; default `name`), page with `page` and `per_page` (20 by default, at most 100).
     *
     * @queryParam filter[department_id] string Only the teams of this department (a UUID). Example: 0198a1c2-0000-7000-8000-000000000020
     * @queryParam filter[name] string Only the team with exactly this name. Example: Backend
     * @queryParam sort string Fields to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Teams per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000040", "department_id": "0198a1c2-0000-7000-8000-000000000020", "name": "Backend", "created_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.department_id": ["The filter.department_id field must be a valid UUID."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [department_id] is not allowed. Allowed: name, created_at."]}}}}
     */
    public function index(Request $request, DataScopeFilter $scope): JsonResponse
    {
        Validator::make($request->query(), ['filter.department_id' => ['uuid']])->validate();

        $list = new ListQuery(
            sortable: ['name' => 'name', 'created_at' => 'created_at'],
            filterable: ['department_id' => 'department_id', 'name' => 'name'],
            defaultSort: 'name',
        );

        $query = Team::query();
        $scope->apply($query, $request, 'team.view', ScopeColumns::teams());

        return response()->json(ListResponse::of($list->paginate($query, $request->query()), TeamResource::class));
    }

    /**
     * Create a team
     *
     * The department must lie in the scope of the person's `team.create` (`DEPARTMENT` scope: their own department and
     * the ones below it). The name must be free among the live teams of the department, whatever the letter case.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000040", "department_id": "0198a1c2-0000-7000-8000-000000000020", "name": "Backend", "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 409 {"error": {"code": "team_name_taken", "message": "Another team of this department is already called [Backend]."}}
     * @response 422 {"error": {"code": "team_department_not_found", "message": "The department does not exist."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"name": ["The name field is required."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"department_id": ["The department id field is required."]}}}}
     */
    public function store(StoreTeamRequest $request, TeamAccess $access, ManageTeams $teams): JsonResponse
    {
        $departmentId = (string) $request->validated('department_id');

        $access->forCreate($request, $departmentId);
        $team = $teams->create((string) $request->validated('name'), $departmentId);

        return (new TeamResource($team))->response()->setStatusCode(201);
    }

    /**
     * Rename a team
     *
     * Only the name changes: a team stays in its department. The team must lie in the scope of the person's
     * `team.update`.
     *
     * @urlParam team string required The team id. Example: 0198a1c2-0000-7000-8000-000000000040
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000040", "department_id": "0198a1c2-0000-7000-8000-000000000020", "name": "Platform", "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "team_name_taken", "message": "Another team of this department is already called [Platform]."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"name": ["The name field is required."]}}}}
     */
    public function update(UpdateTeamRequest $request, Team $team, TeamAccess $access, ManageTeams $teams): JsonResponse
    {
        $access->forTeam($request, 'team.update', $team);

        return (new TeamResource($teams->rename($team, (string) $request->validated('name'))))->response();
    }

    /**
     * Delete a team
     *
     * Soft delete, and only for a team nobody is in. Its name can be used again. The team must lie in the scope of the
     * person's `team.delete`.
     *
     * @urlParam team string required The team id. Example: 0198a1c2-0000-7000-8000-000000000040
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "team_has_members", "message": "People are still in this team. Take them out first."}}
     */
    public function destroy(Request $request, Team $team, TeamAccess $access, ManageTeams $teams): Response
    {
        $access->forTeam($request, 'team.delete', $team);
        $teams->delete($team);

        return response()->noContent();
    }

    /**
     * List the people in a team
     *
     * The employees are named by id (`GET /employees` answers for the rest); an employee who was deleted is left out.
     * The team must lie in the scope of the person's `team.view`. Sort with `sort` (`created_at`, `employee_id`; default
     * `created_at`), page with `page` and `per_page` (20 by default, at most 100).
     *
     * @urlParam team string required The team id. Example: 0198a1c2-0000-7000-8000-000000000040
     *
     * @queryParam sort string Fields to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Members per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"team_id": "0198a1c2-0000-7000-8000-000000000040", "employee_id": "0198a1c2-0000-7000-8000-000000000030", "created_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [team_id] is not allowed. Allowed: created_at, employee_id."]}}}}
     */
    public function members(Request $request, Team $team, TeamAccess $access, EmployeeDirectory $employees): JsonResponse
    {
        $access->forTeam($request, 'team.view', $team);

        $list = new ListQuery(
            sortable: ['created_at' => 'created_at', 'employee_id' => 'employee_id'],
            defaultSort: 'created_at',
            tieBreaker: 'employee_id',
        );

        $query = TeamMember::query()->where('team_id', $team->id);
        $employees->whereExist($query, 'team_members.employee_id');

        return response()->json(ListResponse::of($list->paginate($query, $request->query()), TeamMemberResource::class));
    }

    /**
     * Put an employee in a team
     *
     * The employee can be of any department. The team must lie in the scope of the person's `team.manage_members`.
     *
     * @urlParam team string required The team id. Example: 0198a1c2-0000-7000-8000-000000000040
     *
     * @response 201 {"data": {"team_id": "0198a1c2-0000-7000-8000-000000000040", "employee_id": "0198a1c2-0000-7000-8000-000000000030", "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "team_member_exists", "message": "This employee is already in the team."}}
     * @response 422 {"error": {"code": "team_employee_not_found", "message": "The employee does not exist."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"employee_id": ["The employee id field is required."]}}}}
     */
    public function addMember(AddTeamMemberRequest $request, Team $team, TeamAccess $access, ManageTeams $teams): JsonResponse
    {
        $access->forTeam($request, 'team.manage_members', $team);

        return (new TeamMemberResource($teams->addMember($team, (string) $request->validated('employee_id'))))->response()->setStatusCode(201);
    }

    /**
     * Take an employee out of a team
     *
     * The team must lie in the scope of the person's `team.manage_members`. The employee loses, at once, what they
     * reached only through this team.
     *
     * @urlParam team string required The team id. Example: 0198a1c2-0000-7000-8000-000000000040
     * @urlParam employee string required The employee id. Example: 0198a1c2-0000-7000-8000-000000000030
     *
     * @response 204 scenario="Removed"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function removeMember(Request $request, Team $team, string $employee, TeamAccess $access, ManageTeams $teams): Response
    {
        $access->forTeam($request, 'team.manage_members', $team);
        $teams->removeMember($team, $employee);

        return response()->noContent();
    }
}
