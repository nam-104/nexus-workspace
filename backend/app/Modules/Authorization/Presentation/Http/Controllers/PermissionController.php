<?php

namespace App\Modules\Authorization\Presentation\Http\Controllers;

use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use App\Modules\Authorization\Presentation\Http\Resources\PermissionResource;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Roles
 */
class PermissionController
{
    /**
     * List the permissions
     *
     * The catalog of permissions a role can be given (the same for every workspace; one that has left the catalog is not
     * listed), to draw the permission by scope matrix: `scoped` permissions reach business data and can be given at one of
     * `allowed_scopes` (`OWN`, `DEPARTMENT`, `TENANT`), the others are on or off (`TENANT`). Needs `role.view`. Sort with
     * `sort` (`code`, `module`, `-` in front for descending; default `module,code`), page with `page` and `per_page` (20 by
     * default, at most 100; the catalog has fewer than 100 entries, so `per_page=100` reads all of it).
     *
     * @queryParam sort string Fields to sort by. Example: module,code
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Permissions per page, at most 100. Example: 100
     *
     * @response 200 {"data": [{"code": "employee.view", "module": "employee", "description": "View employee records", "scoped": true, "allowed_scopes": ["OWN", "DEPARTMENT", "TENANT"]}, {"code": "role.view", "module": "role", "description": "List roles and their permissions", "scoped": false, "allowed_scopes": ["TENANT"]}], "meta": {"current_page": 1, "per_page": 100, "total": 2}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [description] is not allowed. Allowed: code, module."]}}}}
     */
    public function index(Request $request): JsonResponse
    {
        $list = new ListQuery(
            sortable: ['code' => 'action', 'module' => 'module'],
            defaultSort: 'module,code',
        );

        return response()->json(ListResponse::of($list->paginate(Permission::query()->active(), $request->query()), PermissionResource::class));
    }
}
