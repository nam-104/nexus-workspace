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

    public function isActiveOrInvited(string $tenantId, string $userId): bool
    {
        return $this->membership($tenantId, $userId)->whereIn('status', ['ACTIVE', 'INVITED'])->exists();
    }

    public function activeMembershipId(string $tenantId, string $userId): ?string
    {
        $id = $this->active($tenantId, $userId)->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * @return Builder<TenantUser>
     */
    private function active(string $tenantId, string $userId): Builder
    {
        return $this->membership($tenantId, $userId)->where('status', 'ACTIVE');
    }

    /**
     * @return Builder<TenantUser>
     */
    private function membership(string $tenantId, string $userId): Builder
    {
        // Soft-deleted rows are excluded by the SoftDeletes scope; TenantScope and RLS narrow to the tenant too.
        return TenantUser::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId);
    }
}
