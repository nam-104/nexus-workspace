<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\EmployeeMembership;

class EloquentEmployeeMembership implements EmployeeMembership
{
    public function isLinked(string $employeeId): bool
    {
        // Soft-deleted rows are excluded by the SoftDeletes scope; TenantScope and RLS narrow to the workspace.
        return TenantUser::query()->where('employee_id', $employeeId)->exists();
    }
}
