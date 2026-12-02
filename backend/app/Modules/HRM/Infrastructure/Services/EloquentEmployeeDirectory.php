<?php

namespace App\Modules\HRM\Infrastructure\Services;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\EmployeeDirectory;

class EloquentEmployeeDirectory implements EmployeeDirectory
{
    public function existingIds(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        // Soft-deleted employees are excluded by the SoftDeletes scope; TenantScope and RLS narrow to the tenant.
        return array_values(array_map('strval', Employee::query()->whereIn('id', $employeeIds)->pluck('id')->all()));
    }
}
