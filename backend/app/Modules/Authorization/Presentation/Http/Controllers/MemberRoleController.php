<?php

namespace App\Modules\Authorization\Presentation\Http\Controllers;

use App\Modules\Authorization\Application\Roles\AssignRoles;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\Authorization\Presentation\Http\Requests\ReplaceMemberRolesRequest;
use App\Modules\Authorization\Presentation\Http\Resources\RoleResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;

/**
 * @group Roles
 */
class MemberRoleController
{
    /**
     * List the roles of a member
     *
     * For an active or invited member of this workspace; anyone else is not found.
     *
     * @urlParam user string required The user id of the member. Example: 0198a1c2-0000-7000-8000-000000000001
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000010", "name": "HR manager", "code": "hr_manager", "is_system": false, "editable": true, "permissions": [{"code": "employee.view", "data_scope": "DEPARTMENT"}], "created_at": "2026-11-04T00:00:00+00:00", "updated_at": "2026-11-04T00:00:00+00:00"}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function show(string $user, AssignRoles $assign): JsonResponse
    {
        return $this->roles($assign->rolesOf(strtolower($user)));
    }

    /**
     * Replace the roles of a member
     *
     * Sends every role the member should hold. Nobody changes their own roles. You can only give or take a role
     * whose permissions you all hold (at the same scope or wider); only the owner gives or takes the admin role; the
     * owner role is never given this way.
     *
     * @urlParam user string required The user id of the member. Example: 0198a1c2-0000-7000-8000-000000000001
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000010", "name": "HR manager", "code": "hr_manager", "is_system": false, "editable": true, "permissions": [{"code": "employee.view", "data_scope": "DEPARTMENT"}], "created_at": "2026-11-04T00:00:00+00:00", "updated_at": "2026-11-04T00:00:00+00:00"}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 403 {"error": {"code": "own_roles", "message": "You cannot change your own roles."}}
     * @response 403 {"error": {"code": "role_owner_only", "message": "Only the owner of the workspace can give or take the admin role."}}
     * @response 403 {"error": {"code": "role_exceeds_your_permissions", "message": "This role reaches further than your own permissions.", "details": {"permissions": ["employee.salary.view"]}}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"roles": ["These roles do not exist in this workspace: 0198a1c2-0000-7000-8000-0000000000ff."]}}}}
     * @response 422 {"error": {"code": "owner_role_not_assignable", "message": "The owner role is not given through roles: ownership is transferred instead."}}
     */
    public function update(ReplaceMemberRolesRequest $request, string $user, AssignRoles $assign): JsonResponse
    {
        $actor = (string) $request->user()?->getAuthIdentifier();

        return $this->roles($assign->replace($actor, strtolower($user), $request->roleIds()));
    }

    /**
     * @param  Collection<int, Role>  $roles
     */
    private function roles(Collection $roles): JsonResponse
    {
        return response()->json(['data' => $roles->map(fn (Role $role) => (new RoleResource($role))->resolve())->values()->all()]);
    }
}
