<?php

namespace App\Modules\Authorization\Application\Roles;

use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\Authorization\Infrastructure\Persistence\Models\UserRole;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The roles a member of the current workspace holds, and replacing them (docs/evidence/P1-10, 10.5 decisions):
 * - only ACTIVE or INVITED members (anyone else: 404, as if they did not exist);
 * - nobody changes their own roles, not even the owner;
 * - every role given or taken away passes RoleChangeGuard::assertMayAssign (never the Owner role; the Admin role
 *   only by the owner; otherwise the person must hold everything the role grants), so nobody can raise someone
 *   above themselves nor strip someone of a role stronger than their own.
 *
 * Writes go through UserRole, so cached permission sets are invalidated. Runs inside the tenant context.
 */
final class AssignRoles
{
    public const MAX_ROLES_PER_MEMBER = 20;

    public function __construct(
        private readonly TenantContext $context,
        private readonly MembershipVerifier $memberships,
        private readonly RoleChangeGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return Collection<int, Role>
     */
    public function rolesOf(string $userId): Collection
    {
        $this->assertMember($userId);

        return $this->held($userId);
    }

    /**
     * @param  list<string>  $roleIds  every role the member should hold
     * @return Collection<int, Role>
     */
    public function replace(string $actorId, string $userId, array $roleIds): Collection
    {
        if ($actorId === $userId) {
            throw new BusinessException('own_roles', 'You cannot change your own roles.', 403);
        }
        $this->assertMember($userId);

        DB::transaction(function () use ($actorId, $userId, $roleIds): void {
            // One change at a time per member: two requests must not each add to what the other just replaced.
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['user_roles:'.$this->context->current().':'.$userId]);

            $wanted = Role::query()->whereIn('id', $roleIds)->get()->keyBy('id');
            $unknown = array_values(array_diff($roleIds, array_keys($wanted->all())));
            if ($unknown !== []) {
                throw ValidationException::withMessages(['roles' => 'These roles do not exist in this workspace: '.implode(', ', $unknown).'.']);
            }

            $current = UserRole::query()->where('user_id', $userId)->with('role')->get()->keyBy('role_id');
            $added = $wanted->diffKeys($current);
            $removed = $current->diffKeys($wanted);

            foreach ($added as $role) {
                $this->guard->assertMayAssign($role, $actorId);
            }
            foreach ($removed as $assignment) {
                if ($assignment->role !== null) {
                    $this->guard->assertMayAssign($assignment->role, $actorId);
                }
            }

            foreach ($removed as $assignment) {
                $assignment->delete();
            }
            foreach ($added as $role) {
                UserRole::query()->create(['user_id' => $userId, 'role_id' => $role->id]);
            }

            $before = $current->map(fn (UserRole $assignment) => $assignment->role?->code)->filter()->sort()->values()->all();
            $after = $wanted->map(fn (Role $role) => $role->code)->sort()->values()->all();
            $this->audit->record('member.roles_replaced', 'user', $userId, ['roles' => $before], ['roles' => $after]);
        });

        return $this->held($userId);
    }

    private function assertMember(string $userId): void
    {
        if (! $this->memberships->isActiveOrInvited((string) $this->context->current(), $userId)) {
            throw new ModelNotFoundException('The member was not found.');
        }
    }

    /**
     * @return Collection<int, Role>
     */
    private function held(string $userId): Collection
    {
        return Role::query()
            ->whereIn('id', UserRole::query()->where('user_id', $userId)->select('role_id'))
            ->with(['permissions' => fn ($q) => $q->active()])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }
}
