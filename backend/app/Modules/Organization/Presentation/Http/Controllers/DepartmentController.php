<?php

namespace App\Modules\Organization\Presentation\Http\Controllers;

use App\Modules\Organization\Application\Departments\DepartmentAccess;
use App\Modules\Organization\Application\Departments\ManageDepartments;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Organization\Presentation\Http\Requests\MoveDepartmentRequest;
use App\Modules\Organization\Presentation\Http\Requests\StoreDepartmentRequest;
use App\Modules\Organization\Presentation\Http\Requests\UpdateDepartmentRequest;
use App\Modules\Organization\Presentation\Http\Resources\DepartmentResource;
use App\Modules\Organization\Presentation\Http\Resources\DepartmentTreeResource;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * @group Departments
 *
 * Departments of the workspace named by `X-Tenant-ID`. Every endpoint needs a signed-in person with the matching
 * `department.*` permission; which departments the person sees depends on the scope of that permission: `TENANT` all of
 * them, `DEPARTMENT` their own department and every department below it, `OWN` their own department only. A person who
 * is not linked to an employee, or whose employee has no department, sees none with `OWN` and `DEPARTMENT`.
 */
class DepartmentController
{
    /**
     * List the departments
     *
     * Only the departments the person's `department.view` scope reaches. Filter with `filter[parent_id]` or
     * `filter[code]` (exact match; a filter only narrows, it never reaches beyond the scope), sort with `sort`
     * (`name`, `code`, `created_at`, `-` in front for descending; default `name`), page with `page` and `per_page` (20
     * by default, at most 100).
     *
     * @queryParam filter[parent_id] string Only the departments directly under this department (a UUID). Example: 0198a1c2-0000-7000-8000-000000000020
     * @queryParam filter[code] string Only the department with this code. Example: SALES
     * @queryParam sort string Fields to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Departments per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000021", "parent_id": "0198a1c2-0000-7000-8000-000000000020", "name": "Sales", "code": "SALES", "created_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.parent_id": ["The filter.parent_id field must be a valid UUID."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [parent_id] is not allowed. Allowed: name, code, created_at."]}}}}
     */
    public function index(Request $request, DataScopeFilter $scope): JsonResponse
    {
        Validator::make($request->query(), ['filter.parent_id' => ['uuid']])->validate();

        $list = new ListQuery(
            sortable: ['name' => 'name', 'code' => 'code', 'created_at' => 'created_at'],
            filterable: ['parent_id' => 'parent_id', 'code' => 'code'],
            defaultSort: 'name',
        );

        $query = Department::query();
        $scope->apply($query, $request, 'department.view', ScopeColumns::departments());

        return response()->json(ListResponse::of($list->paginate($query, $request->query()), DepartmentResource::class));
    }

    /**
     * The department tree
     *
     * The departments the person's `department.view` scope reaches, nested: every node carries its `children`, siblings
     * in name order. Not paged: a workspace has a few hundred departments at most. A person whose scope starts below the
     * top sees the highest department they reach as a root, and its `parent_id` still names the real parent.
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000020", "parent_id": null, "name": "Head office", "code": "HQ", "children": [{"id": "0198a1c2-0000-7000-8000-000000000021", "parent_id": "0198a1c2-0000-7000-8000-000000000020", "name": "Sales", "code": "SALES", "children": []}]}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     */
    public function tree(Request $request, DataScopeFilter $scope): JsonResponse
    {
        $query = Department::query()->orderBy('name')->orderBy('id');
        $scope->apply($query, $request, 'department.view', ScopeColumns::departments());

        $all = $query->get();
        $byParent = $all->groupBy('parent_id');
        $present = $all->keyBy('id');
        foreach ($all as $node) {
            $node->setRelation('children', $byParent->get($node->id, collect()));
        }

        // A root is a node with no parent, or whose parent is outside what the person reaches.
        $roots = $all->filter(fn (Department $node) => $node->parent_id === null || ! $present->has($node->parent_id))->values();

        return response()->json(['data' => DepartmentTreeResource::collection($roots)->resolve($request)]);
    }

    /**
     * Create a department
     *
     * A root department needs `department.create` at `TENANT` scope. With `parent_id` the parent must lie in the
     * person's scope, so someone with `DEPARTMENT` scope can only add departments below their own.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000021", "parent_id": "0198a1c2-0000-7000-8000-000000000020", "name": "Sales", "code": "SALES", "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 409 {"error": {"code": "department_code_taken", "message": "Another department already uses the code [SALES]."}}
     * @response 422 {"error": {"code": "department_parent_not_found", "message": "The parent department does not exist."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"code": ["The code field format is invalid."]}}}}
     */
    public function store(StoreDepartmentRequest $request, DepartmentAccess $access, ManageDepartments $departments): JsonResponse
    {
        $parentId = $request->validated('parent_id');
        $parentId = $parentId === null ? null : (string) $parentId;

        $access->forCreate($request, $parentId);
        $department = $departments->create((string) $request->validated('name'), (string) $request->validated('code'), $parentId);

        return (new DepartmentResource($department))->response()->setStatusCode(201);
    }

    /**
     * Change the name or code of a department
     *
     * Send `name`, `code` or both; what is left out stays. The department must lie in the scope of the person's
     * `department.update`. Where it sits in the tree is changed with `POST /departments/{department}/move`.
     *
     * @urlParam department string required The department id. Example: 0198a1c2-0000-7000-8000-000000000021
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000021", "parent_id": "0198a1c2-0000-7000-8000-000000000020", "name": "Customer care", "code": "CARE", "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "department_code_taken", "message": "Another department already uses the code [CARE]."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"name": ["The name field is required when code is not present."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"name": ["The name field is required when code is not present."], "code": ["The code field is required when name is not present."]}}}}
     */
    public function update(UpdateDepartmentRequest $request, Department $department, DepartmentAccess $access, ManageDepartments $departments): JsonResponse
    {
        $access->forNode($request, 'department.update', $department);

        $name = $request->validated('name');
        $code = $request->validated('code');
        $department = $departments->rename($department, $name === null ? null : (string) $name, $code === null ? null : (string) $code);

        return (new DepartmentResource($department))->response();
    }

    /**
     * Move a department
     *
     * Puts the department, with everything below it, under `parent_id` (null for a root department). `parent_id` must
     * be sent: leaving it out is an error, not a move to the root. Both the department and the new parent must lie in
     * the scope of the person's `department.update`, and a root needs the whole workspace. Moving to the current parent
     * changes nothing and still answers 200.
     *
     * @urlParam department string required The department id. Example: 0198a1c2-0000-7000-8000-000000000021
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000021", "parent_id": "0198a1c2-0000-7000-8000-000000000022", "name": "Sales", "code": "SALES", "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "department_cycle", "message": "A department cannot be moved under itself or one of its own sub-departments."}}
     * @response 422 {"error": {"code": "department_parent_not_found", "message": "The parent department does not exist."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"parent_id": ["The parent id field must be present."]}}}}
     */
    public function move(MoveDepartmentRequest $request, Department $department, DepartmentAccess $access, ManageDepartments $departments): JsonResponse
    {
        $parentId = $request->validated('parent_id');
        $parentId = $parentId === null ? null : (string) $parentId;

        $access->forMove($request, $department, $parentId);

        return (new DepartmentResource($departments->move($department, $parentId)))->response();
    }

    /**
     * Delete a department
     *
     * Soft delete, and only for an empty department: no sub-departments, no teams and no employees. Its code can be used again.
     * The department must lie in the scope of the person's `department.delete`.
     *
     * @urlParam department string required The department id. Example: 0198a1c2-0000-7000-8000-000000000021
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "department_has_children", "message": "This department still has sub-departments. Move or delete them first."}}
     * @response 409 {"error": {"code": "department_has_teams", "message": "This department still has teams. Delete them first."}}
     * @response 409 {"error": {"code": "department_has_employees", "message": "People still work in this department. Move them to another department first."}}
     */
    public function destroy(Request $request, Department $department, DepartmentAccess $access, ManageDepartments $departments): Response
    {
        $access->forNode($request, 'department.delete', $department);
        $departments->delete($department);

        return response()->noContent();
    }
}
