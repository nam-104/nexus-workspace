<?php

namespace App\Modules\Organization\Infrastructure\Services;

use App\Modules\Organization\Application\Departments\DepartmentTreeLock;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Contracts\DepartmentRegistry;

class EloquentDepartmentRegistry implements DepartmentRegistry
{
    public function isLiveUnderLock(string $departmentId): bool
    {
        DepartmentTreeLock::acquire();

        // SoftDeletes leaves out the removed ones; TenantScope and RLS narrow to the workspace.
        return Department::query()->whereKey($departmentId)->exists();
    }
}
