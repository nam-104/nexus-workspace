<?php

namespace App\Modules\Authorization\Application\Roles;

use App\Modules\Authorization\Domain\SystemRole;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\Authorization\Infrastructure\Persistence\Models\UserRole;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\TenantContext;

/**
 * Who may change (rename, re-grant, delete) a role, against privilege escalation and sabotage
 * (docs/plan/p1-10-rbac-ke-hoach.md, mục 5, and the 10.4 decisions in docs/evidence/P1-10):
 * - the Owner role never changes;
 * - the owner of the workspace may change every other role;
 * - the Admin role: only the owner;
 * - nobody changes a role they hold themselves;
 * - otherwise the person must hold every permission of the role, at the same scope or wider, both before and after
 *   the change: nobody can hand out what they do not have, nor strip a role that reaches further than they do.
 *
 * Runs inside the tenant context.
 */
final class RoleChangeGuard
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly MembershipVerifier $memberships,
        private readonly PermissionChecker $permissions,
    ) {}

    /**
     * @param  array<string, DataScope>|null  $after  the grants the role will have, when they change
     */
    public function assertMayChange(Role $role, string $actorId, ?array $after = null): void
    {
        if ($role->systemRole() === SystemRole::Owner) {
            throw new BusinessException('system_role_protected', 'The owner role cannot be changed.', 409);
        }

        if ($this->memberships->isActiveOwner((string) $this->context->current(), $actorId)) {
            return;
        }

        if ($role->systemRole() === SystemRole::Admin) {
            throw new BusinessException('role_owner_only', 'Only the owner of the workspace can change the admin role.', 403);
        }

        if (UserRole::query()->where('user_id', $actorId)->where('role_id', $role->id)->exists()) {
            throw new BusinessException('role_held_by_you', 'You cannot change a role you hold yourself.', 403);
        }

        $held = $this->permissions->effective($actorId);
        $missing = array_values(array_unique([
            ...$this->notCovered($held, $this->grantsOf($role)),
            ...$this->notCovered($held, $after ?? []),
        ]));
        sort($missing);

        if ($missing !== []) {
            throw new BusinessException('role_exceeds_your_permissions', 'This role reaches further than your own permissions.', 403, ['permissions' => $missing]);
        }
    }

    /**
     * The grants a role has now (deprecated permissions left out: they grant nothing).
     *
     * @return array<string, DataScope>
     */
    public function grantsOf(Role $role): array
    {
        $grants = [];
        foreach ($role->permissions()->active()->get() as $permission) {
            $grants[$permission->action] = $permission->grant->data_scope;
        }

        return $grants;
    }

    /**
     * @param  array<string, DataScope>  $held
     * @param  array<string, DataScope>  $wanted
     * @return list<string> codes the person lacks, or holds at a narrower scope
     */
    private function notCovered(array $held, array $wanted): array
    {
        $missing = [];
        foreach ($wanted as $code => $scope) {
            if (! isset($held[$code]) || ! $held[$code]->covers($scope)) {
                $missing[] = $code;
            }
        }

        return $missing;
    }
}
