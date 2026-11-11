<?php

namespace App\Modules\HRM\Presentation\Http\Controllers;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\HRM\Presentation\Http\Resources\EmployeeResource;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * @group Employees
 *
 * Employees of the workspace named by `X-Tenant-ID`. Every endpoint needs a signed-in person with the matching
 * `employee.*` permission; which employees the person sees depends on the scope of that permission: `TENANT` all of
 * them, `DEPARTMENT` the employees of their own department and of every department below it, `OWN` their own record
 * only. A person who is not linked to an employee sees none with `OWN`; with `DEPARTMENT`, none unless their employee has
 * a department.
 */
class EmployeeController
{
    /**
     * List the employees
     *
     * Only the employees the person's `employee.view` scope reaches. Filter with `filter[department_id]` or
     * `filter[status]` (exact match; a filter only narrows, it never reaches beyond the scope), sort with `sort`
     * (`full_name`, `employee_code`, `joined_date`, `created_at`, `-` in front for descending; default `full_name`), page
     * with `page` and `per_page` (20 by default, at most 100).
     *
     * @queryParam filter[department_id] string Only the employees of this department itself, not of the departments below it (a UUID). Example: 0198a1c2-0000-7000-8000-000000000021
     * @queryParam filter[status] string Only the employees with this status. Example: ACTIVE
     * @queryParam sort string Fields to sort by. Example: -joined_date
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Employees per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000030", "employee_code": "E-0001", "full_name": "Jane Doe", "email": "jane@example.test", "phone": null, "status": "ACTIVE", "department_id": "0198a1c2-0000-7000-8000-000000000021", "joined_date": "2025-03-01", "created_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.department_id": ["The filter.department_id field must be a valid UUID."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [email] is not allowed. Allowed: full_name, employee_code, joined_date, created_at."]}}}}
     */
    public function index(Request $request, DataScopeFilter $scope): JsonResponse
    {
        Validator::make($request->query(), ['filter.department_id' => ['uuid']])->validate();

        $list = new ListQuery(
            sortable: ['full_name' => 'full_name', 'employee_code' => 'employee_code', 'joined_date' => 'joined_date', 'created_at' => 'created_at'],
            filterable: ['department_id' => 'department_id', 'status' => 'status'],
            defaultSort: 'full_name',
        );

        $query = Employee::query();
        $scope->apply($query, $request, 'employee.view', ScopeColumns::employees());

        return response()->json(ListResponse::of($list->paginate($query, $request->query()), EmployeeResource::class));
    }
}
