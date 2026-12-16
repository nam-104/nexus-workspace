<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Application\Integration\ManageIntegrationTokens;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\MemberOffboarding;
use App\Shared\Contracts\PermissionCache;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\TenantContext;

class EloquentMemberOffboarding implements MemberOffboarding
{
    /** The value of tenant_users.suspension_reason for a member suspended because their employee left. */
    public const string REASON = 'EMPLOYEE_TERMINATED';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ManageIntegrationTokens $tokens,
        private readonly PermissionCache $cache,
        private readonly TenantContext $context,
    ) {}

    public function lockMemberOf(string $employeeId): ?string
    {
        // Removed (soft-deleted) members are excluded by the SoftDeletes scope; TenantScope and RLS narrow to the workspace.
        $id = TenantUser::query()->where('employee_id', $employeeId)->lockForUpdate()->value('id');

        return is_string($id) ? $id : null;
    }

    public function linkedMemberId(string $employeeId): ?string
    {
        $id = TenantUser::query()->where('employee_id', $employeeId)->value('id');

        return is_string($id) ? $id : null;
    }

    public function suspend(string $employeeId): void
    {
        $member = $this->locked($employeeId);
        if ($member === null) {
            return;
        }

        if ($member->is_owner) {
            throw new BusinessException('owner_cannot_be_offboarded', 'This employee is the owner of the workspace. Unlink the member first, or hand the workspace over.', 409);
        }
        // Whoever leaves takes the tokens they made with them, however the member stands. Only an active member is
        // suspended: one who is suspended already was suspended for a reason that is not ours, and keeps it.
        $revoked = $this->tokens->revokeCreatedBy($this->tenant(), $member->user_id);
        if ($member->status !== 'ACTIVE') {
            return;
        }

        $member->forceFill(['status' => 'SUSPENDED', 'suspension_reason' => self::REASON])->save();

        $this->audit->record(
            'member.suspended', 'member', $member->id,
            ['status' => 'ACTIVE'], ['status' => 'SUSPENDED', 'reason' => self::REASON, 'employee_id' => $employeeId, 'revoked_count' => $revoked],
        );
        $this->cache->invalidateTenant();
    }

    public function reinstate(string $employeeId): void
    {
        $member = $this->locked($employeeId);
        if ($member === null || $member->status !== 'SUSPENDED' || $member->suspension_reason !== self::REASON) {
            return;
        }

        $member->forceFill(['status' => 'ACTIVE', 'suspension_reason' => null])->save();

        $this->audit->record(
            'member.reinstated', 'member', $member->id,
            ['status' => 'SUSPENDED', 'reason' => self::REASON], ['status' => 'ACTIVE', 'employee_id' => $employeeId],
        );
        $this->cache->invalidateTenant();
    }

    private function locked(string $employeeId): ?TenantUser
    {
        return TenantUser::query()->where('employee_id', $employeeId)->lockForUpdate()->first();
    }

    private function tenant(): string
    {
        return (string) $this->context->current();
    }
}
