<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\MemberEmployee;

class EloquentMemberEmployee implements MemberEmployee
{
    public function employeeIdOf(string $tenantId, string $userId): ?string
    {
        // Soft-deleted rows are excluded by the SoftDeletes scope; TenantScope and RLS narrow to the tenant too.
        $employeeId = TenantUser::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'ACTIVE')
            ->value('employee_id');

        return is_string($employeeId) ? $employeeId : null;
    }
}
