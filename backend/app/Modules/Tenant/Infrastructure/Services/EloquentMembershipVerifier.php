<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\MembershipVerifier;

class EloquentMembershipVerifier implements MembershipVerifier
{
    public function isActiveMember(string $tenantId, string $userId): bool
    {
        // Soft-deleted rows are excluded by the SoftDeletes scope; TenantScope and RLS narrow to the tenant too.
        return TenantUser::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'ACTIVE')
            ->exists();
    }
}
