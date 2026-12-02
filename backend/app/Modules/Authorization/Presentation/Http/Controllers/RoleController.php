<?php

namespace App\Modules\Authorization\Presentation\Http\Controllers;

use App\Modules\Authorization\Application\Roles\ManageRoles;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\Authorization\Presentation\Http\Requests\ReplaceRolePermissionsRequest;
use App\Modules\Authorization\Presentation\Http\Requests\StoreRoleRequest;
use App\Modules\Authorization\Presentation\Http\Requests\UpdateRoleRequest;
use App\Modules\Authorization\Presentation\Http\Resources\RoleResource;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Roles
 *
 * Roles of the workspace named by `X-Tenant-ID`. Every endpoint needs a signed-in person with the matching
 * `role.*` permission. Changing a role also needs every permission the role has (at the same scope or wider), before
 * and after the change; nobody changes a role they hold; only the owner changes the admin role; the owner role never
 * changes.
 */
class RoleController
{
    /**
     * List the roles
     *
     * Sort with `sort` (`name`, `created_at`, `-` in front for descending; default `name`), page with `page` and
     * `per_page` (20 by default, at most 100). No filters.
     *
     * @queryParam sort string Fields to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Roles per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000010", "name": "HR manager", "code": "hr_manager", "is_system": false, "editable": true, "permissions": [{"code": "employee.view", "data_scope": "DEPARTMENT"}], "created_at": "2026-11-04T00:00:00+00:00", "updated_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [code] is not allowed. Allowed: name, created_at."]}}}}
     */
    public function index(Request $request): JsonResponse
    {
        $list = new ListQuery(
            sortable: ['name' => 'name', 'created_at' => 'created_at'],
            defaultSort: 'name',
        );

        $page = $list->paginate(Role::query()->with(['permissions' => fn ($q) => $q->active()]), $request->query());

        return response()->json(ListResponse::of($page, RoleResource::class));
    }

    /**
     * Create a role
     *
     * A custom role without permissions; grant them with `PUT /roles/{role}/permissions`.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000010", "name": "HR manager", "code": "hr_manager", "is_system": false, "editable": true, "permissions": [], "created_at": "2026-11-04T00:00:00+00:00", "updated_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 409 {"error": {"code": "role_code_taken", "message": "Another role already uses the code [hr_manager]."}}
     * @response 409 {"error": {"code": "role_limit_reached", "message": "This workspace has reached its limit of 100 roles. Delete one first."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"code": ["The code field format is invalid."]}}}}
     */
    public function store(StoreRoleRequest $request, ManageRoles $roles): JsonResponse
    {
        $role = $roles->create((string) $request->validated('name'), (string) $request->validated('code'));

        return $this->show($role)->setStatusCode(201);
    }

    /**
     * Show a role
     *
     * @urlParam role string required The role id. Example: 0198a1c2-0000-7000-8000-000000000010
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000010", "name": "HR manager", "code": "hr_manager", "is_system": false, "editable": true, "permissions": [{"code": "employee.view", "data_scope": "DEPARTMENT"}], "created_at": "2026-11-04T00:00:00+00:00", "updated_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function show(Role $role): JsonResponse
    {
        $role->load(['permissions' => fn ($q) => $q->active()]);

        return response()->json(['data' => (new RoleResource($role))->resolve()]);
    }

    /**
     * Rename a role
     *
     * Only the name changes; the code of a role is fixed.
     *
     * @urlParam role string required The role id. Example: 0198a1c2-0000-7000-8000-000000000010
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000010", "name": "People team", "code": "hr_manager", "is_system": false, "editable": true, "permissions": [], "created_at": "2026-11-04T00:00:00+00:00", "updated_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 403 {"error": {"code": "role_owner_only", "message": "Only the owner of the workspace can change the admin role."}}
     * @response 403 {"error": {"code": "role_held_by_you", "message": "You cannot change a role you hold yourself."}}
     * @response 403 {"error": {"code": "role_exceeds_your_permissions", "message": "This role reaches further than your own permissions.", "details": {"permissions": ["employee.salary.view"]}}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "system_role_protected", "message": "The owner role cannot be changed."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"code": ["The code field is prohibited."]}}}}
     */
    public function update(UpdateRoleRequest $request, Role $role, ManageRoles $roles): JsonResponse
    {
        return $this->show($roles->rename($role, $this->actor($request), (string) $request->validated('name')));
    }

    /**
     * Replace the permissions of a role
     *
     * Sends the whole list the role should have. `employee.*` and `department.*` need a `data_scope` (`employee.*` may be `TEAM` too); the others take
     * none. You can only grant what you hold yourself, at the same scope or wider.
     *
     * @urlParam role string required The role id. Example: 0198a1c2-0000-7000-8000-000000000010
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000010", "name": "HR manager", "code": "hr_manager", "is_system": false, "editable": true, "permissions": [{"code": "employee.view", "data_scope": "DEPARTMENT"}, {"code": "role.view", "data_scope": "TENANT"}], "created_at": "2026-11-04T00:00:00+00:00", "updated_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 403 {"error": {"code": "role_owner_only", "message": "Only the owner of the workspace can change the admin role."}}
     * @response 403 {"error": {"code": "role_held_by_you", "message": "You cannot change a role you hold yourself."}}
     * @response 403 {"error": {"code": "role_exceeds_your_permissions", "message": "This role reaches further than your own permissions.", "details": {"permissions": ["employee.salary.view"]}}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "system_role_protected", "message": "The owner role cannot be changed."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"permissions.0.data_scope": ["This permission needs a data_scope (OWN, DEPARTMENT or TENANT)."]}}}}
     */
    public function updatePermissions(ReplaceRolePermissionsRequest $request, Role $role, ManageRoles $roles): JsonResponse
    {
        return $this->show($roles->replacePermissions($role, $this->actor($request), $request->grants()));
    }

    /**
     * Delete a role
     *
     * Built-in roles cannot be deleted, nor a role someone still holds.
     *
     * @urlParam role string required The role id. Example: 0198a1c2-0000-7000-8000-000000000010
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 403 {"error": {"code": "role_held_by_you", "message": "You cannot change a role you hold yourself."}}
     * @response 403 {"error": {"code": "role_exceeds_your_permissions", "message": "This role reaches further than your own permissions.", "details": {"permissions": ["employee.salary.view"]}}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "role_in_use", "message": "People still hold this role. Take it away from them first."}}
     * @response 409 {"error": {"code": "system_role_protected", "message": "A built-in role cannot be deleted."}}
     */
    public function destroy(Request $request, Role $role, ManageRoles $roles): Response
    {
        $roles->delete($role, $this->actor($request));

        return response()->noContent();
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
