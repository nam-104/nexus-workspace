<?php

namespace App\Modules\HRM\Infrastructure\Services;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\PositionOccupancy;

class EloquentPositionOccupancy implements PositionOccupancy
{
    public function isHeld(string $positionId): bool
    {
        // SoftDeletes leaves out the removed ones; TenantScope and RLS narrow to the tenant.
        return Employee::query()->where('position_id', $positionId)->exists();
    }
}
