<?php

namespace App\Modules\HRM\Infrastructure\Services;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\EmployeeDirectory;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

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

    public function whereExist(EloquentBuilder|QueryBuilder $query, string $column): void
    {
        $query->whereIn($column, Employee::query()->select('employees.id'));
    }
}
