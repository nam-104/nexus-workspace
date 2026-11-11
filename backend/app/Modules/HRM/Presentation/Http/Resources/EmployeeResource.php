<?php

namespace App\Modules\HRM\Presentation\Http\Resources;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Http\Resources\GuardedResource;
use Illuminate\Http\Request;

/**
 * An employee. The columns of today (code, name, work email and phone, status, department, joined date) are not
 * sensitive: which rows a caller sees is decided by the data scope of the list. Salary, contract and personal data come
 * with Phase 2 and 6; each is added to fields() and named in guardedFields() with its permission
 * (employee.salary.view, employee.contract.view, employee.personal_data.view), and the architecture test fails the
 * resource until it is. user_id (the back-reference to the account) is never shown.
 *
 * @property Employee $resource
 */
class EmployeeResource extends GuardedResource
{
    protected function guardedFields(): array
    {
        return [];
    }

    protected function fields(Request $request): array
    {
        $employee = $this->resource;

        return [
            'id' => $employee->id,
            'employee_code' => $employee->employee_code,
            'full_name' => $employee->full_name,
            'email' => $employee->email,
            'phone' => $employee->phone,
            'status' => $employee->status,
            'department_id' => $employee->department_id,
            'joined_date' => $employee->joined_date?->toDateString(),
            'created_at' => $employee->created_at->toIso8601String(),
        ];
    }
}
