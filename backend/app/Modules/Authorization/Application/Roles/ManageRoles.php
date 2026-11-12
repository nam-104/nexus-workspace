<?php

namespace App\Modules\Authorization\Application\Roles;

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\DataScope;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Creating, renaming, re-granting and deleting the roles of the current workspace. Runs inside the tenant context;
 * the route checks the role.* permission, RoleChangeGuard the rules against escalation. Writes go through the models,
 * so cached permission sets are invalidated (PermissionCacheVersion).
 */
final class ManageRoles
{
    /** A workspace needs a handful of roles; the cap stops a runaway script, not a real organisation. */
    public const MAX_ROLES = 100;

    public function __construct(
        private readonly RoleChangeGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * A new custom role, without permissions (they are granted with replacePermissions()).
     */
    public function create(string $name, string $code): Role
    {
        return DB::transaction(function () use ($name, $code): Role {
            // One creation at a time per workspace, so the cap and the code check hold under concurrent requests.
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['roles:'.app('current_tenant_id')]);

            if (Role::query()->count() >= self::MAX_ROLES) {
                throw new BusinessException('role_limit_reached', 'This workspace has reached its limit of '.self::MAX_ROLES.' roles. Delete one first.', 409);
            }
            if (Role::query()->where('code', $code)->exists()) {
                throw new BusinessException('role_code_taken', "Another role already uses the code [{$code}].", 409);
            }

            try {
                $role = Role::query()->create(['name' => $name, 'code' => $code]);
            } catch (QueryException $e) {
                // uq_roles_code, should a writer outside this use case have raced us.
                throw $e->getCode() === '23505' ? new BusinessException('role_code_taken', "Another role already uses the code [{$code}].", 409) : $e;
            }

            $this->audit->record('role.created', 'role', $role->id, newValues: ['name' => $name, 'code' => $code]);

            return $role;
        });
    }

    public function rename(Role $role, string $actorId, string $name): Role
    {
        $this->guard->assertMayChange($role, $actorId);

        DB::transaction(function () use ($role, $name): void {
            $old = $role->name;
            $role->update(['name' => $name]);
            $this->audit->record('role.renamed', 'role', $role->id, ['name' => $old], ['name' => $name]);
        });

        return $role;
    }

    /**
     * Replaces every grant of the role with the given ones.
     *
     * @param  array<string, DataScope>  $grants  permission code => scope; codes and scopes already validated
     */
    public function replacePermissions(Role $role, string $actorId, array $grants): Role
    {
        foreach ($grants as $code => $scope) {
            if (! PermissionCatalog::find($code)?->allows($scope)) {
                throw new InvalidArgumentException("[{$code}] cannot be granted at scope [{$scope->value}].");
            }
        }

        $this->guard->assertMayChange($role, $actorId, $grants);

        DB::transaction(function () use ($role, $grants): void {
            $wanted = [];
            foreach (Permission::query()->active()->whereIn('action', array_keys($grants))->get(['id', 'action']) as $permission) {
                $wanted[$permission->id] = ['data_scope' => $grants[$permission->action]];
            }

            // Only active permissions are replaced. Grants of deprecated ones stay: they grant nothing, and a
            // permission that returns to the catalog comes back as the workspace had it.
            $before = $this->grantsOf($role);
            $current = array_map('strval', $role->permissions()->active()->pluck('permissions.id')->all());
            $removed = array_values(array_diff($current, array_keys($wanted)));
            if ($removed !== []) {
                $role->permissions()->detach($removed);
            }
            $role->permissions()->syncWithoutDetaching($wanted);
            // The role changed even though its own row did not: its updated_at says so.
            $role->updateTimestamps();
            $role->save();

            $this->audit->record('role.permissions_replaced', 'role', $role->id, ['permissions' => $before], ['permissions' => $this->grantsOf($role)]);
        });

        return $role->refresh();
    }

    public function delete(Role $role, string $actorId): void
    {
        if ($role->is_system) {
            throw new BusinessException('system_role_protected', 'A built-in role cannot be deleted.', 409);
        }

        $this->guard->assertMayChange($role, $actorId);

        DB::transaction(function () use ($role): void {
            if ($role->assignments()->exists()) {
                throw new BusinessException('role_in_use', 'People still hold this role. Take it away from them first.', 409);
            }

            $role->delete();
            $this->audit->record('role.deleted', 'role', $role->id, ['name' => $role->name, 'code' => $role->code]);
        });
    }

    /**
     * The active grants of the role, as code => scope, in code order (what the audit log keeps of a change).
     *
     * @return array<string, string>
     */
    private function grantsOf(Role $role): array
    {
        $grants = [];
        foreach ($role->permissions()->active()->get() as $permission) {
            $grants[$permission->action] = $permission->grant->data_scope->value;
        }
        ksort($grants);

        return $grants;
    }
}
