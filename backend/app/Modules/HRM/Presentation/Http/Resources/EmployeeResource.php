<?php

namespace App\Modules\HRM\Presentation\Http\Resources;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Http\Resources\GuardedResource;
use Illuminate\Http\Request;

/**
 * An employee. Code, name, work email and phone, status, department, position and joined date are not sensitive: which
 * rows a caller sees is decided by the data scope of the list. Salary, contract and personal data are confidential and
 * guarded by employee.salary.view, employee.contract.view and employee.personal_data.view; a caller who may not see one
 * gets a response without that field at all, and the response that does show one is audited by ConfidentialReadAudit.
 * user_id (the back-reference to the account) and national_id_index are never shown.
 *
 * @property Employee $resource
 */
class EmployeeResource extends GuardedResource
{
    protected function guardedFields(): array
    {
        return [
            'salary' => 'employee.salary.view',
            'contract' => 'employee.contract.view',
            'national_id' => 'employee.personal_data.view',
            'date_of_birth' => 'employee.personal_data.view',
            'address' => 'employee.personal_data.view',
            'bank_account' => 'employee.personal_data.view',
        ];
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
            'position_id' => $employee->position_id,
            'joined_date' => $employee->joined_date?->toDateString(),
            'salary' => $employee->salary,
            'contract' => $employee->contract,
            'national_id' => $employee->national_id,
            'date_of_birth' => $employee->date_of_birth,
            'address' => $employee->address,
            'bank_account' => $employee->bank_account,
            'created_at' => $employee->created_at->toIso8601String(),
        ];
    }
}
