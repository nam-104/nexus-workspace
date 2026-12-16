<?php

namespace App\Modules\HRM\Infrastructure\Services;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\EmployeeAccountLink;
use App\Shared\Contracts\EmployeeLinkTarget;
use LogicException;

class EloquentEmployeeAccountLink implements EmployeeAccountLink
{
    public function lockForLinking(string $employeeId): ?EmployeeLinkTarget
    {
        // Soft-deleted employees are excluded by the SoftDeletes scope; TenantScope and RLS narrow to the workspace.
        return $this->target(Employee::query()->whereKey($employeeId)->lockForUpdate()->first());
    }

    public function lockMatchingEmail(string $email): ?EmployeeLinkTarget
    {
        return $this->target(Employee::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->lockForUpdate()->first());
    }

    public function assignUser(string $employeeId, string $userId): void
    {
        // A query update, not fill(): user_id is not mass-assignable, the link flow is the only writer.
        if (Employee::query()->whereKey($employeeId)->update(['user_id' => $userId]) !== 1) {
            throw new LogicException('The employee to link was not locked first, or it is gone.');
        }
    }

    public function clearUser(string $employeeId, ?string $expectedUserId = null): void
    {
        Employee::withTrashed()
            ->whereKey($employeeId)
            ->when($expectedUserId !== null, fn ($query) => $query->where('user_id', $expectedUserId))
            ->update(['user_id' => null]);
    }

    private function target(?Employee $employee): ?EmployeeLinkTarget
    {
        return $employee === null ? null : new EmployeeLinkTarget($employee->id, $employee->department_id, $employee->status, $employee->user_id);
    }
}
