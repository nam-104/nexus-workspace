<?php

namespace App\Modules\HRM\Infrastructure\Services;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\DepartmentOccupancy;

class EloquentDepartmentOccupancy implements DepartmentOccupancy
{
    public function hasEmployees(string $departmentId): bool
    {
        // SoftDeletes leaves out the removed ones; TenantScope and RLS narrow to the tenant.
        return Employee::query()->where('department_id', $departmentId)->exists();
    }
}
