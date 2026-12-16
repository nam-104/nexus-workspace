<?php

namespace App\Modules\HRM\Presentation\Http\Controllers;

use App\Modules\HRM\Application\Employees\ConfidentialReadAudit;
use App\Modules\HRM\Application\Employees\EmployeeAccess;
use App\Modules\HRM\Application\Employees\EmployeeSearch;
use App\Modules\HRM\Application\Employees\ManageEmployees;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\HRM\Presentation\Http\Requests\ChangeEmployeeStatusRequest;
use App\Modules\HRM\Presentation\Http\Requests\StoreEmployeeRequest;
use App\Modules\HRM\Presentation\Http\Requests\UpdateEmployeeRequest;
use App\Modules\HRM\Presentation\Http\Resources\EmployeeResource;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * @group Employees
 *
 * Employees of the workspace named by `X-Tenant-ID`. Every endpoint needs a signed-in person with the matching
 * `employee.*` permission; which employees the person reaches depends on the scope of that permission: `TENANT` all of
 * them, `DEPARTMENT` the employees of their own department and of every department below it, `OWN` their own record
 * only. A person who is not linked to an employee reaches none with `OWN`; with `DEPARTMENT`, none unless their employee
 * has a department.
 *
 * Salary, contract and personal data (`national_id`, `date_of_birth`, `address`, `bank_account`) are confidential. A
 * response holds a group only for a person with its `employee.salary.view`, `employee.contract.view` or
 * `employee.personal_data.view` permission, whose scope reaches that employee; for anyone else the fields are not there
 * at all (not `null`). A request that names a confidential field in its body, with any value, needs the matching
 * `.update` permission for the whole of it, or the answer is 403 and nothing is written. Every response that shows a
 * confidential field, and every write of one, is recorded in the audit log.
 */
class EmployeeController
{
    /**
     * List the employees
     *
     * Only the employees the person's `employee.view` scope reaches. Filter with `filter[department_id]`,
     * `filter[position_id]` or `filter[status]` (exact match), search with `filter[q]` (a part of the name, the code or the
     * email, whatever the case; `%` and `_` are plain characters), or look up one national id with `filter[national_id]`
     * (any way of writing it; needs `employee.personal_data.view`, 403 without it, and only finds the employees both that
     * permission and `employee.view` reach). A filter only narrows, it never reaches beyond the scope. Sort with `sort`
     * (`full_name`, `employee_code`, `joined_date`, `created_at`, `-` in front for descending; default `full_name`), page
     * with `page` and `per_page` (20 by default, at most 100).
     *
     * @queryParam filter[department_id] string Only the employees of this department itself, not of the departments below it (a UUID). Example: 0198a1c2-0000-7000-8000-000000000021
     * @queryParam filter[position_id] string Only the employees with this position (a UUID). Example: 0198a1c2-0000-7000-8000-000000000030
     * @queryParam filter[status] string Only the employees with this status. Example: ACTIVE
     * @queryParam filter[q] string A part of the name, the code or the email, at most 100 characters. Example: nguyen
     * @queryParam filter[national_id] string Exactly this national id (9 or 12 digits; spaces, dots and dashes are ignored). Needs `employee.personal_data.view`. Example: 079201003456
     * @queryParam sort string Fields to sort by. Example: -joined_date
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Employees per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000030", "employee_code": "E-0001", "full_name": "Jane Doe", "email": "jane@example.test", "phone": null, "status": "ACTIVE", "department_id": "0198a1c2-0000-7000-8000-000000000021", "position_id": null, "joined_date": "2025-03-01", "created_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.department_id": ["The filter.department_id field must be a valid UUID."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [email] is not allowed. Allowed: full_name, employee_code, joined_date, created_at."]}}}}
     */
    public function index(Request $request, DataScopeFilter $scope, EmployeeSearch $search, ConfidentialReadAudit $audit): JsonResponse
    {
        Validator::make($request->query(), ['filter.department_id' => ['uuid']])->validate();

        $list = new ListQuery(
            sortable: ['full_name' => 'full_name', 'employee_code' => 'employee_code', 'joined_date' => 'joined_date', 'created_at' => 'created_at'],
            filterable: ['department_id' => 'department_id', 'position_id' => 'position_id', 'status' => 'status'],
            defaultSort: 'full_name',
        );

        $query = Employee::query();
        $scope->apply($query, $request, 'employee.view', ScopeColumns::employees());

        $input = $search->apply($query, $request);

        $body = ListResponse::of($list->paginate($query, $input), EmployeeResource::class);
        $audit->flush($request);

        return response()->json($body);
    }

    /**
     * Show an employee
     *
     * The employee has to lie in the scope of the person's `employee.view`. A confidential group is in the response
     * only when the person holds its view permission with a scope that reaches this employee.
     *
     * @urlParam employee string required The employee id. Example: 0198a1c2-0000-7000-8000-000000000030
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000030", "employee_code": "E-0001", "full_name": "Jane Doe", "email": "jane@example.test", "phone": null, "status": "ACTIVE", "department_id": "0198a1c2-0000-7000-8000-000000000021", "position_id": null, "joined_date": "2025-03-01", "salary": {"amount": 15000000, "currency": "VND"}, "contract": {"type": "PERMANENT", "start_date": "2025-03-01", "end_date": null}, "national_id": "079201003456", "date_of_birth": "1995-04-17", "address": "12 Nguyen Hue, Ho Chi Minh City", "bank_account": "9704221234567890", "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function show(Request $request, Employee $employee, EmployeeAccess $access, ConfidentialReadAudit $audit): JsonResponse
    {
        $access->assertInScope($request, 'employee.view', $employee);

        $data = (new EmployeeResource($employee))->resolve($request);
        $audit->flush($request, $employee->id);

        return response()->json(['data' => $data]);
    }

    /**
     * Create an employee
     *
     * `employee_code`, `full_name` and `email` are required. A confidential field in the body (`salary`, `contract`,
     * `national_id`, `date_of_birth`, `address`, `bank_account`) needs its `.update` permission, with any value, or the
     * answer is 403 and nothing is created. With a narrow `employee.create` scope the `department_id` has to be one the
     * scope reaches. Answers 201 with the employee, as the person may see it.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000030", "employee_code": "E-0001", "full_name": "Jane Doe", "email": "jane@example.test", "phone": null, "status": "ACTIVE", "department_id": null, "position_id": null, "joined_date": null, "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted.", "details": {"fields": ["salary"]}}}
     * @response 409 {"error": {"code": "employee_code_taken", "message": "Another employee already uses this employee code."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"email": ["The email field must be a valid email address."]}}}}
     * @response 422 {"error": {"code": "department_not_found", "message": "The department does not exist."}}
     */
    public function store(StoreEmployeeRequest $request, ManageEmployees $employees, ConfidentialReadAudit $audit): JsonResponse
    {
        $employee = $employees->create($request->payload());

        $data = (new EmployeeResource($employee))->resolve($request);
        $audit->flush($request, $employee->id);

        return response()->json(['data' => $data], 201);
    }

    /**
     * Change an employee
     *
     * Send the fields to change; what is left out stays, `null` clears a field that may be empty, and a body that
     * changes nothing is answered 200 without any audit entry. The employee has to lie in the scope of the person's
     * `employee.update`, and so does the department they are moved to. A confidential field in the body needs its
     * `.update` permission for the employee as they are and as they would be after the move, or the answer is 403 and
     * nothing is written.
     *
     * @urlParam employee string required The employee id. Example: 0198a1c2-0000-7000-8000-000000000030
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000030", "employee_code": "E-0001", "full_name": "Jane Smith", "email": "jane@example.test", "phone": null, "status": "ACTIVE", "department_id": null, "position_id": null, "joined_date": null, "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted.", "details": {"fields": ["salary"]}}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "employee_email_taken", "message": "Another employee already uses this email."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"full_name": ["The full name field must not be empty."]}}}}
     * @response 422 {"error": {"code": "position_not_found", "message": "The position does not exist."}}
     */
    public function update(UpdateEmployeeRequest $request, Employee $employee, EmployeeAccess $access, ManageEmployees $employees, ConfidentialReadAudit $audit): JsonResponse
    {
        $data = $request->payload();
        if (array_key_exists('department_id', $data)) {
            $access->assertMayPlace($request, 'employee.update', $employee, $data['department_id']);
        }

        $employee = $employees->update($employee, $data);

        $body = (new EmployeeResource($employee))->resolve($request);
        $audit->flush($request, $employee->id);

        return response()->json(['data' => $body]);
    }

    /**
     * Change the status of an employee
     *
     * `ACTIVE`, `LEAVE` or `TERMINATED`, with an optional `reason` that goes to the audit log. The employee has to lie in
     * the scope of the person's `employee.update`. The status of an employee who already has it is left alone.
     *
     * Offboarding: when the employee becomes `TERMINATED`, the member linked to them is suspended in the same step (their
     * next request in this workspace is refused with `not_a_member`; their account, their device tokens and their other
     * workspaces are untouched) and the integration tokens that member made in this workspace are revoked. When the
     * employee comes back (`ACTIVE` or `LEAVE`), a member who was suspended because the employee left is active again;
     * revoked tokens are not restored, and a member suspended for another reason stays suspended. `LEAVE` does not suspend
     * anyone. The owner of the workspace cannot be offboarded (409): unlink the member first.
     *
     * @urlParam employee string required The employee id. Example: 0198a1c2-0000-7000-8000-000000000030
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000030", "employee_code": "E-0001", "full_name": "Jane Doe", "email": "jane@example.test", "phone": null, "status": "LEAVE", "department_id": null, "position_id": null, "joined_date": null, "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "owner_cannot_be_offboarded", "message": "This employee is the owner of the workspace. Unlink the member first, or hand the workspace over."}}
     * @response 409 {"error": {"code": "employee_status_conflict", "message": "The employee was being linked or unlinked at the same time. Try again."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"status": ["The selected status is invalid."]}}}}
     */
    public function status(ChangeEmployeeStatusRequest $request, Employee $employee, ManageEmployees $employees, ConfidentialReadAudit $audit): JsonResponse
    {
        $employee = $employees->changeStatus($employee, (string) $request->validated('status'), $request->validated('reason'));

        $data = (new EmployeeResource($employee))->resolve($request);
        $audit->flush($request, $employee->id);

        return response()->json(['data' => $data]);
    }

    /**
     * Delete an employee
     *
     * Soft delete. The employee has to lie in the scope of the person's `employee.delete`, and no member of the
     * workspace may be linked to them. Their code, email and national id can be used again.
     *
     * @urlParam employee string required The employee id. Example: 0198a1c2-0000-7000-8000-000000000030
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "employee_linked_to_member", "message": "A member of this workspace is linked to this employee. Unlink them first."}}
     */
    public function destroy(Request $request, Employee $employee, EmployeeAccess $access, ManageEmployees $employees): Response
    {
        $access->assertInScope($request, 'employee.delete', $employee);
        $employees->delete($employee);

        return response()->noContent();
    }
}
