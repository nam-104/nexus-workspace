<?php

namespace App\Modules\HRM\Infrastructure\Services;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\EmployeePlacement;

class EloquentEmployeePlacement implements EmployeePlacement
{
    public function departmentIdOf(string $employeeId): ?string
    {
        // Soft-deleted employees are excluded by the SoftDeletes scope; TenantScope and RLS narrow to the tenant.
        $departmentId = Employee::query()->whereKey($employeeId)->value('department_id');

        return is_string($departmentId) ? $departmentId : null;
    }
}
