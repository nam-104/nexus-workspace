<?php

namespace App\Modules\Project\Presentation\Http\Controllers;

use App\Modules\Project\Application\CodeNameSearch;
use App\Modules\Project\Application\Projects\ManageProjects;
use App\Modules\Project\Application\Projects\ProjectAccess;
use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Services\CandidateReader;
use App\Modules\Project\Infrastructure\Services\MemberNames;
use App\Modules\Project\Infrastructure\Services\ProjectRoster;
use App\Modules\Project\Presentation\Http\Requests\AddProjectMemberRequest;
use App\Modules\Project\Presentation\Http\Requests\ChangeProjectStatusRequest;
use App\Modules\Project\Presentation\Http\Requests\StoreProjectRequest;
use App\Modules\Project\Presentation\Http\Requests\UpdateProjectMemberRequest;
use App\Modules\Project\Presentation\Http\Requests\UpdateProjectRequest;
use App\Modules\Project\Presentation\Http\Resources\MemberCandidateResource;
use App\Modules\Project\Presentation\Http\Resources\ProjectMemberResource;
use App\Modules\Project\Presentation\Http\Resources\ProjectResource;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @group Projects
 *
 * Projects of the tenant named by `X-Tenant-ID`, each in one project workspace. Every endpoint needs a signed-in person
 * with the matching `project.*` permission; which projects the person reaches depends on the scope of that permission:
 * `TENANT` all of them, `PARTICIPANT` the projects they are an active member of and every project of a workspace they are
 * an active `OWNER` of. With `PARTICIPANT` any of those may look; changing a project needs `MANAGER` in it or `OWNER` of its
 * workspace. A project moves `PLANNED` → `ACTIVE` → `ON_HOLD` or `COMPLETED`, back to `ACTIVE` from either; any status
 * but `ARCHIVED` can be archived, and an archived project is read-only until it is restored to the status it left.
 *
 * `abilities` says what the person who asks may do with the project as it is now: `update` (its fields, status, archiving,
 * board, labels and sprints), `restore`, `manage_members`, `delete` and `create_task`.
 */
class ProjectController
{
    /**
     * List the projects
     *
     * Only the projects the person's `project.view` scope reaches. Filter with `filter[workspace_id]`, `filter[status]`,
     * `filter[code]` or `filter[name]` (exact match; a filter only narrows, it never reaches beyond the scope), sort with
     * `sort` (`code`, `name`, `status`, `created_at`, `-` in front for descending; default `name`), page with `page` and
     * `per_page` (20 by default, at most 100).
     *
     * @queryParam filter[workspace_id] string Only the projects of this workspace (a UUID). Example: 0198a1c2-0000-7000-8000-000000000060
     * @queryParam filter[status] string Only the projects in this status: PLANNED, ACTIVE, ON_HOLD, COMPLETED or ARCHIVED. Example: ACTIVE
     * @queryParam filter[archived] string `false` leaves archived projects out, `true` keeps only them; without it both are listed. Example: false
     * @queryParam filter[q] string Only the projects whose code or name contains this text, whatever the letter case; at most 100 characters. Example: mob
     * @queryParam filter[code] string Only the project with exactly this code. Example: MOB
     * @queryParam filter[name] string Only the projects with exactly this name. Example: Mobile app 2.0
     * @queryParam sort string Fields to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Projects per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000070", "workspace_id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOB", "name": "Mobile app 2.0", "description": null, "status": "ACTIVE", "status_before_archive": null, "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": true, "restore": false, "manage_members": true, "delete": true, "create_task": true}}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.status": ["The selected filter.status is invalid."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [description] is not allowed. Allowed: code, name, status, created_at."]}}}}
     */
    public function index(Request $request, DataScopeFilter $scope, ProjectAccess $access): JsonResponse
    {
        Validator::make($request->query(), [
            'filter.workspace_id' => ['uuid'],
            'filter.status' => [Rule::in(Project::STATUSES)],
            'filter.archived' => ['sometimes', 'required', 'in:true,false'],
        ])->validate();

        $list = new ListQuery(
            sortable: ['code' => 'code', 'name' => 'name', 'status' => 'status', 'created_at' => 'created_at'],
            filterable: ['workspace_id' => 'workspace_id', 'status' => 'status', 'code' => 'code', 'name' => 'name'],
            defaultSort: 'name',
        );

        $query = Project::query();
        $scope->apply($query, $request, 'project.view', ScopeColumns::projects());

        $input = CodeNameSearch::apply($query, $request);
        if (Arr::has($input, 'filter.archived')) {
            $query->where('status', Arr::get($input, 'filter.archived') === 'true' ? '=' : '<>', ProjectStatus::ARCHIVED);
            Arr::forget($input, 'filter.archived');
        }

        $page = $list->paginate($query, $input);
        /** @var list<Project> $projects */
        $projects = $page->items();
        $access->tell($request, $projects);

        return response()->json(ListResponse::of($page, ProjectResource::class));
    }

    /**
     * Create a project
     *
     * The project starts `PLANNED`. The code must be free among the live projects of the tenant. With `PARTICIPANT` scope
     * the person must be an active `OWNER` or `MEMBER` of the workspace (not a `VIEWER`). The person becomes the project's
     * `MANAGER` when they are an active member of the workspace; with `TENANT` scope alone they are not put in it.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000070", "workspace_id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOB", "name": "Mobile app 2.0", "description": null, "status": "PLANNED", "status_before_archive": null, "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": true, "restore": false, "manage_members": true, "delete": true, "create_task": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 409 {"error": {"code": "project_code_taken", "message": "Another project is already called [MOB]."}}
     * @response 422 {"error": {"code": "workspace_not_found", "message": "The project workspace does not exist."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"code": ["The code field is required."]}}}}
     */
    public function store(StoreProjectRequest $request, ProjectAccess $access, ManageProjects $projects): JsonResponse
    {
        $workspace = $access->forCreate($request, (string) $request->validated('workspace_id'));

        $project = $projects->create(
            $workspace,
            (string) $request->validated('code'),
            (string) $request->validated('name'),
            $request->validated('description'),
            (string) $request->user()?->getAuthIdentifier(),
        );

        return $this->answer($request, $access, $project)->setStatusCode(201);
    }

    /**
     * Show a project
     *
     * The project must lie in the scope of the person's `project.view`.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000070", "workspace_id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOB", "name": "Mobile app 2.0", "description": null, "status": "ARCHIVED", "status_before_archive": "COMPLETED", "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": false, "restore": true, "manage_members": false, "delete": true, "create_task": false}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function show(Request $request, Project $project, ProjectAccess $access): JsonResponse
    {
        $access->forView($request, $project);

        return $this->answer($request, $access, $project);
    }

    /**
     * Change a project
     *
     * Only the name and the description, and only the fields sent; send `description: null` to clear it. The code and
     * the workspace never change, and the status has its own endpoints. An archived project cannot be changed. With
     * `PARTICIPANT` scope the person must be the project's `MANAGER` or an `OWNER` of its workspace.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000070", "workspace_id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOB", "name": "Mobile app 2.1", "description": null, "status": "ACTIVE", "status_before_archive": null, "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": true, "restore": false, "manage_members": true, "delete": true, "create_task": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"code": ["The code field is prohibited."]}}}}
     */
    public function update(UpdateProjectRequest $request, Project $project, ProjectAccess $access, ManageProjects $projects): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return $this->answer($request, $access, $projects->update($project, $request->changes()));
    }

    /**
     * Move a project to another status
     *
     * `PLANNED` → `ACTIVE`; `ACTIVE` → `ON_HOLD` or `COMPLETED`; `ON_HOLD` → `ACTIVE`; `COMPLETED` → `ACTIVE`. Anything
     * else, the same status included, is refused with the moves the current status allows. Archiving has its own
     * endpoint. Needs `project.update`, with the same reach as changing the project.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000070", "workspace_id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOB", "name": "Mobile app 2.0", "description": null, "status": "ACTIVE", "status_before_archive": null, "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": true, "restore": false, "manage_members": true, "delete": true, "create_task": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_status_invalid", "message": "A project cannot go from [PLANNED] to [COMPLETED].", "details": {"from": "PLANNED", "to": "COMPLETED", "allowed": ["ACTIVE"]}}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"status": ["The selected status is invalid."]}}}}
     */
    public function changeStatus(ChangeProjectStatusRequest $request, Project $project, ProjectAccess $access, ManageProjects $projects): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return $this->answer($request, $access, $projects->changeStatus($project, (string) $request->validated('status')));
    }

    /**
     * Archive a project
     *
     * From any status but `ARCHIVED`; the status it leaves is kept in `status_before_archive`, for restoring. The project
     * is read-only while archived. Needs `project.update`, with the same reach as changing the project.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000070", "workspace_id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOB", "name": "Mobile app 2.0", "description": null, "status": "ARCHIVED", "status_before_archive": "COMPLETED", "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": false, "restore": true, "manage_members": false, "delete": true, "create_task": false}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     */
    public function archive(Request $request, Project $project, ProjectAccess $access, ManageProjects $projects): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return $this->answer($request, $access, $projects->archive($project));
    }

    /**
     * Restore an archived project
     *
     * Back to the status it was archived from. Needs `project.update`, with the same reach as changing the project.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000070", "workspace_id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOB", "name": "Mobile app 2.0", "description": null, "status": "COMPLETED", "status_before_archive": null, "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": true, "restore": false, "manage_members": true, "delete": true, "create_task": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_not_archived", "message": "This project is not archived."}}
     */
    public function restore(Request $request, Project $project, ProjectAccess $access, ManageProjects $projects): JsonResponse
    {
        $access->forChange($request, 'project.update', $project);

        return $this->answer($request, $access, $projects->restore($project));
    }

    /**
     * Delete a project
     *
     * Soft delete, archived or not: its code can be used again, and its people lose it at once. With `PARTICIPANT` scope
     * the person must be the project's `MANAGER` or an `OWNER` of its workspace.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function destroy(Request $request, Project $project, ProjectAccess $access, ManageProjects $projects): Response
    {
        $access->forChange($request, 'project.delete', $project);
        $projects->delete($project);

        return response()->noContent();
    }

    /**
     * List the people in a project
     *
     * People are named by user id (`GET /members` answers for the rest). `status` is that of their membership of the
     * tenant: someone who is not `ACTIVE` stays listed but holds nothing in the project until they are again; someone who
     * left the tenant is left out. Archived projects can be looked at too. The project must lie in the scope of the
     * person's `project.view`. Sort with `sort` (`created_at`, `role`; default `created_at`), page with `page` and
     * `per_page` (20 by default, at most 100).
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @queryParam sort string Fields to sort by. Example: role
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Members per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"project_id": "0198a1c2-0000-7000-8000-000000000070", "user_id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Alice Nguyen", "role": "MANAGER", "status": "ACTIVE", "created_at": "2026-12-22T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [user_id] is not allowed. Allowed: created_at, role."]}}}}
     */
    public function members(Request $request, Project $project, ProjectAccess $access, ProjectRoster $roster, MemberNames $names): JsonResponse
    {
        $access->forView($request, $project);

        $list = new ListQuery(
            sortable: ['created_at' => 'project_members.created_at', 'role' => 'project_members.role'],
            defaultSort: 'created_at',
            tieBreaker: 'project_members.tenant_user_id',
        );

        $page = $list->paginate($roster->members($project->id), $request->query());
        /** @var list<ProjectMember> $members */
        $members = $page->items();
        $names->put($members);

        return response()->json(ListResponse::of($page, ProjectMemberResource::class));
    }

    /**
     * List who can be put in a project
     *
     * The people of the project's workspace whose membership of the tenant is `ACTIVE` and who are not in the project yet, by
     * name: only the id and the name, for the person who manages the members of this project and may not hold
     * `member.view`. Needs what adding a member needs, but answers for an archived project too. Search with `filter[q]`
     * (names only, never e-mail addresses), page with `page` and `per_page` (20 by default, at most 100). The list takes
     * no `sort`.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @queryParam filter[q] string Only the people whose name contains this text, whatever the letter case; at most 100 characters. Example: binh
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer People per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "Binh Tran"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.q": ["The filter.q field must not be greater than 100 characters."]}}}}
     */
    public function memberCandidates(Request $request, Project $project, ProjectAccess $access, CandidateReader $candidates): JsonResponse
    {
        $access->forChange($request, 'project.manage_members', $project);

        return response()->json(ListResponse::of($candidates->forProject($project, $request->query()), MemberCandidateResource::class));
    }

    /**
     * Put a person in a project
     *
     * The person must be an active member of the project's workspace, in any role there. Not while the project is
     * archived. With `PARTICIPANT` scope the caller must be the project's `MANAGER` or an `OWNER` of its workspace.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     *
     * @response 201 {"data": {"project_id": "0198a1c2-0000-7000-8000-000000000070", "user_id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "Binh Tran", "role": "MEMBER", "status": "ACTIVE", "created_at": "2026-12-22T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_member_exists", "message": "This person is already in the project."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "project_member_not_in_workspace", "message": "The person is not an active member of the project's workspace."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"role": ["The selected role is invalid."]}}}}
     */
    public function addMember(AddProjectMemberRequest $request, Project $project, ProjectAccess $access, ManageProjects $projects, MemberNames $names): JsonResponse
    {
        $access->forChange($request, 'project.manage_members', $project);

        $member = $projects->addMember($project, (string) $request->validated('user_id'), (string) $request->validated('role'));
        $names->put([$member]);

        return (new ProjectMemberResource($member))->response()->setStatusCode(201);
    }

    /**
     * Change the role of a person in a project
     *
     * Not while the project is archived. No last `MANAGER` is kept: an `OWNER` of the workspace can always step in. With
     * `PARTICIPANT` scope the caller must be the project's `MANAGER` or an `OWNER` of its workspace.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam user string required The user id of the member. Example: 0198a1c2-0000-7000-8000-000000000011
     *
     * @response 200 {"data": {"project_id": "0198a1c2-0000-7000-8000-000000000070", "user_id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "Binh Tran", "role": "VIEWER", "status": "ACTIVE", "created_at": "2026-12-22T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"role": ["The selected role is invalid."]}}}}
     */
    public function updateMember(UpdateProjectMemberRequest $request, Project $project, string $user, ProjectAccess $access, ManageProjects $projects, MemberNames $names): JsonResponse
    {
        $access->forChange($request, 'project.manage_members', $project);

        $member = $projects->changeMemberRole($project, $user, (string) $request->validated('role'));
        $names->put([$member]);

        return (new ProjectMemberResource($member))->response();
    }

    /**
     * Take a person out of a project
     *
     * They lose, at once, what they reached only through this project. Not while the project is archived. With
     * `PARTICIPANT` scope the caller must be the project's `MANAGER` or an `OWNER` of its workspace.
     *
     * @urlParam project string required The project id. Example: 0198a1c2-0000-7000-8000-000000000070
     * @urlParam user string required The user id of the member. Example: 0198a1c2-0000-7000-8000-000000000011
     *
     * @response 204 scenario="Removed"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "project_archived", "message": "This project is archived. Restore it first."}}
     */
    public function removeMember(Request $request, Project $project, string $user, ProjectAccess $access, ManageProjects $projects): Response
    {
        $access->forChange($request, 'project.manage_members', $project);
        $projects->removeMember($project, $user);

        return response()->noContent();
    }

    /** The project as every answer gives it, with what the caller may do with it. */
    private function answer(Request $request, ProjectAccess $access, Project $project): JsonResponse
    {
        $access->tell($request, [$project]);

        return (new ProjectResource($project))->response();
    }
}
