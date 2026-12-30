<?php

namespace App\Modules\Project\Presentation\Http\Controllers;

use App\Modules\Project\Application\CodeNameSearch;
use App\Modules\Project\Application\Workspaces\ManageWorkspaces;
use App\Modules\Project\Application\Workspaces\WorkspaceAccess;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Project\Infrastructure\Services\CandidateReader;
use App\Modules\Project\Infrastructure\Services\MemberNames;
use App\Modules\Project\Infrastructure\Services\WorkspaceRoster;
use App\Modules\Project\Presentation\Http\Requests\AddWorkspaceMemberRequest;
use App\Modules\Project\Presentation\Http\Requests\StoreWorkspaceRequest;
use App\Modules\Project\Presentation\Http\Requests\UpdateWorkspaceMemberRequest;
use App\Modules\Project\Presentation\Http\Requests\UpdateWorkspaceRequest;
use App\Modules\Project\Presentation\Http\Resources\MemberCandidateResource;
use App\Modules\Project\Presentation\Http\Resources\WorkspaceMemberResource;
use App\Modules\Project\Presentation\Http\Resources\WorkspaceResource;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Project workspaces
 *
 * Project workspaces of the tenant named by `X-Tenant-ID`: groups of projects, each with its own members and their role
 * in it (`OWNER`, `MEMBER`, `VIEWER`). Not the tenant itself. Every endpoint needs a signed-in person with the matching
 * `project_workspace.*` permission; which workspaces the person reaches depends on the scope of that permission:
 * `TENANT` all of them, whatever their role in it, `PARTICIPANT` the ones they are an active member of. With
 * `PARTICIPANT` any role may look, and only an `OWNER` of the workspace may change it or its members. A workspace always
 * keeps at least one owner whose membership of the tenant is `ACTIVE`.
 *
 * `abilities` says what the person who asks may do with the workspace: `update`, `delete`, `manage_members` and
 * `create_project`. An action may still be refused for its state (a workspace that holds projects is not deleted).
 */
class WorkspaceController
{
    /**
     * List the project workspaces
     *
     * Only the workspaces the person's `project_workspace.view` scope reaches. Filter with `filter[code]` or `filter[name]`
     * (exact match; a filter only narrows, it never reaches beyond the scope), sort with `sort` (`code`, `name`,
     * `created_at`, `-` in front for descending; default `name`), page with `page` and `per_page` (20 by default, at most
     * 100).
     *
     * @queryParam filter[q] string Only the workspaces whose code or name contains this text, whatever the letter case; at most 100 characters. Example: mob
     * @queryParam filter[code] string Only the workspace with exactly this code. Example: MOBILE
     * @queryParam filter[name] string Only the workspaces with exactly this name. Example: Mobile apps
     * @queryParam sort string Fields to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Workspaces per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOBILE", "name": "Mobile apps", "description": null, "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": true, "delete": true, "manage_members": true, "create_project": true}}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [description] is not allowed. Allowed: code, name, created_at."]}}}}
     */
    public function index(Request $request, DataScopeFilter $scope, WorkspaceAccess $access): JsonResponse
    {
        $list = new ListQuery(
            sortable: ['code' => 'code', 'name' => 'name', 'created_at' => 'created_at'],
            filterable: ['code' => 'code', 'name' => 'name'],
            defaultSort: 'name',
        );

        $query = Workspace::query();
        $scope->apply($query, $request, 'project_workspace.view', ScopeColumns::workspaces());

        $page = $list->paginate($query, CodeNameSearch::apply($query, $request));
        /** @var list<Workspace> $workspaces */
        $workspaces = $page->items();
        $access->tell($request, $workspaces);

        return response()->json(ListResponse::of($page, WorkspaceResource::class));
    }

    /**
     * Create a project workspace
     *
     * The person who creates it becomes its first `OWNER`. The code must be free among the live workspaces of the tenant.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOBILE", "name": "Mobile apps", "description": "Everything about the iOS and Android apps.", "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": true, "delete": true, "manage_members": true, "create_project": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 409 {"error": {"code": "workspace_code_taken", "message": "Another workspace is already called [MOBILE]."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"code": ["The code field is required."]}}}}
     */
    public function store(StoreWorkspaceRequest $request, WorkspaceAccess $access, ManageWorkspaces $workspaces): JsonResponse
    {
        $workspace = $workspaces->create(
            (string) $request->validated('code'),
            (string) $request->validated('name'),
            $request->validated('description'),
            (string) $request->user()?->getAuthIdentifier(),
        );

        $access->tell($request, [$workspace]);

        return (new WorkspaceResource($workspace))->response()->setStatusCode(201);
    }

    /**
     * Show a project workspace
     *
     * The workspace must lie in the scope of the person's `project_workspace.view`.
     *
     * @urlParam workspace string required The workspace id. Example: 0198a1c2-0000-7000-8000-000000000060
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOBILE", "name": "Mobile apps", "description": null, "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": true, "delete": true, "manage_members": true, "create_project": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function show(Request $request, Workspace $workspace, WorkspaceAccess $access): JsonResponse
    {
        $access->forView($request, $workspace);
        $access->tell($request, [$workspace]);

        return (new WorkspaceResource($workspace))->response();
    }

    /**
     * Change a project workspace
     *
     * Only the fields sent change; send `description: null` to clear it. With `PARTICIPANT` scope the person must be an
     * `OWNER` of the workspace.
     *
     * @urlParam workspace string required The workspace id. Example: 0198a1c2-0000-7000-8000-000000000060
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000060", "code": "MOBILE-APPS", "name": "Mobile apps", "description": null, "created_by": "0198a1c2-0000-7000-8000-000000000010", "created_at": "2026-12-22T00:00:00+00:00", "updated_at": "2026-12-22T00:00:00+00:00", "abilities": {"update": true, "delete": true, "manage_members": true, "create_project": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "workspace_code_taken", "message": "Another workspace is already called [MOBILE-APPS]."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"name": ["Send at least one of code, name and description."]}}}}
     */
    public function update(UpdateWorkspaceRequest $request, Workspace $workspace, WorkspaceAccess $access, ManageWorkspaces $workspaces): JsonResponse
    {
        $access->forChange($request, 'project_workspace.update', $workspace);

        $workspace = $workspaces->update($workspace, $request->changes());
        $access->tell($request, [$workspace]);

        return (new WorkspaceResource($workspace))->response();
    }

    /**
     * Delete a project workspace
     *
     * Soft delete: its code can be used again, and its members lose access at once. A workspace that still holds a project,
     * archived or not, is not deleted. With `PARTICIPANT` scope the person must be an `OWNER` of the workspace.
     *
     * @urlParam workspace string required The workspace id. Example: 0198a1c2-0000-7000-8000-000000000060
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "workspace_has_projects", "message": "Projects are still in this workspace, archived ones too. Delete them first."}}
     */
    public function destroy(Request $request, Workspace $workspace, WorkspaceAccess $access, ManageWorkspaces $workspaces): Response
    {
        $access->forChange($request, 'project_workspace.delete', $workspace);
        $workspaces->delete($workspace);

        return response()->noContent();
    }

    /**
     * List the people in a project workspace
     *
     * People are named by user id (`GET /members` answers for the rest). `status` is that of their membership of the
     * tenant: someone who is not `ACTIVE` stays listed but holds nothing in the workspace until they are again; someone
     * who left the tenant is left out. The workspace must lie in the scope of the person's `project_workspace.view`. Sort
     * with `sort` (`created_at`, `role`; default `created_at`), page with `page` and `per_page` (20 by default, at most
     * 100).
     *
     * @urlParam workspace string required The workspace id. Example: 0198a1c2-0000-7000-8000-000000000060
     *
     * @queryParam sort string Fields to sort by. Example: role
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Members per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"workspace_id": "0198a1c2-0000-7000-8000-000000000060", "user_id": "0198a1c2-0000-7000-8000-000000000010", "full_name": "Alice Nguyen", "role": "OWNER", "status": "ACTIVE", "created_at": "2026-12-22T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [user_id] is not allowed. Allowed: created_at, role."]}}}}
     */
    public function members(Request $request, Workspace $workspace, WorkspaceAccess $access, WorkspaceRoster $roster, MemberNames $names): JsonResponse
    {
        $access->forView($request, $workspace);

        $list = new ListQuery(
            sortable: ['created_at' => 'workspace_members.created_at', 'role' => 'workspace_members.role'],
            defaultSort: 'created_at',
            tieBreaker: 'workspace_members.tenant_user_id',
        );

        $page = $list->paginate($roster->members($workspace->id), $request->query());
        /** @var list<WorkspaceMember> $members */
        $members = $page->items();
        $names->put($members);

        return response()->json(ListResponse::of($page, WorkspaceMemberResource::class));
    }

    /**
     * List who can be put in a project workspace
     *
     * The people of the tenant whose membership is `ACTIVE` and who are not in the workspace yet, by name: only the id and
     * the name, for the person who manages the members of this workspace and may not hold `member.view`. Needs what adding
     * a member needs. Search with `filter[q]` (names only, never e-mail addresses), page with `page` and `per_page` (20 by
     * default, at most 100). The list takes no `sort`.
     *
     * @urlParam workspace string required The workspace id. Example: 0198a1c2-0000-7000-8000-000000000060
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
    public function memberCandidates(Request $request, Workspace $workspace, WorkspaceAccess $access, CandidateReader $candidates): JsonResponse
    {
        $access->forChange($request, 'project_workspace.manage_members', $workspace);

        return response()->json(ListResponse::of($candidates->forWorkspace($workspace->id, $request->query()), MemberCandidateResource::class));
    }

    /**
     * Put a person in a project workspace
     *
     * The person must be an `ACTIVE` member of the tenant. With `PARTICIPANT` scope the caller must be an `OWNER` of the
     * workspace.
     *
     * @urlParam workspace string required The workspace id. Example: 0198a1c2-0000-7000-8000-000000000060
     *
     * @response 201 {"data": {"workspace_id": "0198a1c2-0000-7000-8000-000000000060", "user_id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "Binh Tran", "role": "MEMBER", "status": "ACTIVE", "created_at": "2026-12-22T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "workspace_member_exists", "message": "This person is already in the workspace."}}
     * @response 422 {"error": {"code": "workspace_member_not_found", "message": "The person is not an active member of the organisation."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"role": ["The selected role is invalid."]}}}}
     */
    public function addMember(AddWorkspaceMemberRequest $request, Workspace $workspace, WorkspaceAccess $access, ManageWorkspaces $workspaces, MemberNames $names): JsonResponse
    {
        $access->forChange($request, 'project_workspace.manage_members', $workspace);

        $member = $workspaces->addMember($workspace, (string) $request->validated('user_id'), (string) $request->validated('role'));
        $names->put([$member]);

        return (new WorkspaceMemberResource($member))->response()->setStatusCode(201);
    }

    /**
     * Change the role of a person in a project workspace
     *
     * The last `OWNER` whose membership of the tenant is `ACTIVE` keeps that role. With `PARTICIPANT` scope the caller
     * must be an `OWNER` of the workspace.
     *
     * @urlParam workspace string required The workspace id. Example: 0198a1c2-0000-7000-8000-000000000060
     * @urlParam user string required The user id of the member. Example: 0198a1c2-0000-7000-8000-000000000011
     *
     * @response 200 {"data": {"workspace_id": "0198a1c2-0000-7000-8000-000000000060", "user_id": "0198a1c2-0000-7000-8000-000000000011", "full_name": "Binh Tran", "role": "VIEWER", "status": "ACTIVE", "created_at": "2026-12-22T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "workspace_last_owner", "message": "A workspace keeps at least one active owner. Make someone else owner first."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"role": ["The selected role is invalid."]}}}}
     */
    public function updateMember(UpdateWorkspaceMemberRequest $request, Workspace $workspace, string $user, WorkspaceAccess $access, ManageWorkspaces $workspaces, MemberNames $names): JsonResponse
    {
        $access->forChange($request, 'project_workspace.manage_members', $workspace);

        $member = $workspaces->changeRole($workspace, $user, (string) $request->validated('role'));
        $names->put([$member]);

        return (new WorkspaceMemberResource($member))->response();
    }

    /**
     * Take a person out of a project workspace
     *
     * They lose, at once, what they reached only through this workspace, and leave every project of it, archived ones
     * included. The last `OWNER` whose membership of the tenant
     * is `ACTIVE` cannot be taken out. With `PARTICIPANT` scope the caller must be an `OWNER` of the workspace.
     *
     * @urlParam workspace string required The workspace id. Example: 0198a1c2-0000-7000-8000-000000000060
     * @urlParam user string required The user id of the member. Example: 0198a1c2-0000-7000-8000-000000000011
     *
     * @response 204 scenario="Removed"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "workspace_last_owner", "message": "A workspace keeps at least one active owner. Make someone else owner first."}}
     */
    public function removeMember(Request $request, Workspace $workspace, string $user, WorkspaceAccess $access, ManageWorkspaces $workspaces): Response
    {
        $access->forChange($request, 'project_workspace.manage_members', $workspace);
        $workspaces->removeMember($workspace, $user);

        return response()->noContent();
    }
}
