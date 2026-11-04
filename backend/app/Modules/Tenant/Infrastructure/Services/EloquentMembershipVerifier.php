<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\MembershipVerifier;
use Illuminate\Database\Eloquent\Builder;

class EloquentMembershipVerifier implements MembershipVerifier
{
    public function isActiveMember(string $tenantId, string $userId): bool
    {
        return $this->active($tenantId, $userId)->exists();
    }

    public function isActiveOwner(string $tenantId, string $userId): bool
    {
        return $this->active($tenantId, $userId)->where('is_owner', true)->exists();
    }

    /**
     * @return Builder<TenantUser>
     */
    private function active(string $tenantId, string $userId): Builder
    {
        // Soft-deleted rows are excluded by the SoftDeletes scope; TenantScope and RLS narrow to the tenant too.
        return TenantUser::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'ACTIVE');
    }
}
