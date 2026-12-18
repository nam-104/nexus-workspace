<?php

namespace App\Modules\Tenant\Application\Members;

use App\Modules\Tenant\Application\Integration\ManageIntegrationTokens;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\EmployeeAccountLink;
use App\Shared\Contracts\PermissionCache;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Suspending a member of the current workspace by hand, and letting them back in. Runs inside the tenant context; the route
 * checks member.update.
 *
 * - A suspended member is refused at once by every request they make in this workspace (IdentifyTenant), and the
 *   integration tokens they made are revoked with the suspension, as when their employee leaves (P2-07). The account and the
 *   other workspaces are not touched.
 * - A suspension made here carries no reason in the member row (`suspension_reason` stays null): only the suspension that an
 *   employee leaving makes names its reason (EMPLOYEE_TERMINATED), which is what lets the employee coming back undo exactly
 *   that one. A member suspended here stays suspended when their employee returns.
 * - Letting a member back is refused while the employee they are linked to has left: the status of the employee, or the link,
 *   is changed first. A member whose link is gone, or whose employee was deleted, is let back as any other.
 * - Locks are taken member first, employee second, as everywhere (ManageMemberEmployeeLink, EloquentMemberOffboarding).
 */
final class ManageMemberStatus
{
    public function __construct(
        private readonly EmployeeAccountLink $employees,
        private readonly ManageIntegrationTokens $tokens,
        private readonly AuditLogger $audit,
        private readonly PermissionCache $cache,
        private readonly TenantContext $context,
    ) {}

    /**
     * @throws BusinessException owner_cannot_be_suspended (409), cannot_suspend_yourself (409), member_not_active (409), member_already_suspended (409)
     */
    public function suspend(Request $request, TenantUser $member, ?string $reason): TenantUser
    {
        $actorId = (string) $request->user()?->getAuthIdentifier();

        return DB::transaction(function () use ($member, $actorId, $reason): TenantUser {
            $current = $this->lockedMember($member);

            if ($current->is_owner) {
                throw new BusinessException('owner_cannot_be_suspended', 'The owner of the workspace cannot be suspended. Hand the workspace over first.', 409);
            }
            if ($current->user_id === $actorId) {
                throw new BusinessException('cannot_suspend_yourself', 'You cannot suspend yourself.', 409);
            }
            if ($current->status === 'INVITED') {
                throw new BusinessException('member_not_active', 'This person has not accepted the invitation yet.', 409);
            }
            if ($current->status === 'SUSPENDED') {
                throw new BusinessException('member_already_suspended', 'This member is suspended already.', 409);
            }

            $revoked = $this->tokens->revokeCreatedBy((string) $this->context->current(), $current->user_id);
            $current->forceFill(['status' => 'SUSPENDED', 'suspension_reason' => null])->save();

            $this->audit->record(
                'member.suspended', 'member', $current->id,
                ['status' => 'ACTIVE'], array_filter(['status' => 'SUSPENDED', 'reason' => 'manual', 'note' => $reason, 'revoked_count' => $revoked], fn (mixed $value): bool => $value !== null),
            );
            $this->cache->invalidateTenant();

            return $current;
        });
    }

    /**
     * @throws BusinessException member_not_suspended (409), member_employee_terminated (409)
     */
    public function reactivate(TenantUser $member): TenantUser
    {
        return DB::transaction(function () use ($member): TenantUser {
            $current = $this->lockedMember($member);

            if ($current->status !== 'SUSPENDED') {
                throw new BusinessException('member_not_suspended', 'This member is not suspended.', 409);
            }

            if ($current->employee_id !== null) {
                $target = $this->employees->lockForLinking($current->employee_id);
                if ($target !== null && $target->isTerminated()) {
                    throw new BusinessException('member_employee_terminated', 'The employee this member is linked to has left. Change the status of the employee, or unlink the member, first.', 409);
                }
            }

            $before = ['status' => 'SUSPENDED', 'reason' => $current->suspension_reason ?? 'manual'];
            $current->forceFill(['status' => 'ACTIVE', 'suspension_reason' => null])->save();

            $this->audit->record('member.reactivated', 'member', $current->id, $before, ['status' => 'ACTIVE']);
            $this->cache->invalidateTenant();

            return $current;
        });
    }

    /** The member read again under the lock; gone meanwhile (removed) is a 404 like any other missing member. */
    private function lockedMember(TenantUser $member): TenantUser
    {
        return TenantUser::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
    }
}
