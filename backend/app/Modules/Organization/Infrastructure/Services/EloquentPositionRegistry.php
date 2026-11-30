<?php

namespace App\Modules\Organization\Infrastructure\Services;

use App\Modules\Organization\Infrastructure\Persistence\Models\Position;
use App\Shared\Contracts\PositionRegistry;

class EloquentPositionRegistry implements PositionRegistry
{
    public function isLiveUnderLock(string $positionId): bool
    {
        // FOR SHARE waits for a delete in progress (FOR UPDATE) and blocks one that starts later until we commit.
        // SoftDeletes leaves out the removed ones; TenantScope and RLS narrow to the workspace.
        return Position::query()->whereKey($positionId)->sharedLock()->first(['id']) !== null;
    }
}
