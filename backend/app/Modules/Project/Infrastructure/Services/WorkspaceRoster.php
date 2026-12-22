<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who is in a project workspace, read through tenant_users: the API names people by user_id, the table by their tenant
 * membership. Only the live tenant_users row of a user counts (a person who left and came back has an old, soft-deleted
 * one); a member whose live row is not ACTIVE is still listed, but holds no role (activeRoleOf) and does not count as an
 * owner. Runs inside the tenant context, which TenantScope and RLS hold to; the joins name the tenant as well.
 */
final class WorkspaceRoster
{
    public function __construct(private readonly TenantContext $context) {}

    /** The live, ACTIVE tenant membership of a user, or null: only such a person can be put in a workspace. */
    public function activeTenantUserId(string $userId): ?string
    {
        $id = DB::table('tenant_users')
            ->where('tenant_id', $this->tenantId())
            ->where('user_id', $userId)
            ->where('status', 'ACTIVE')
            ->whereNull('deleted_at')
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    /** The member a user is in the workspace, by their live tenant membership whatever its status, or null. */
    public function member(string $workspaceId, string $userId): ?WorkspaceMember
    {
        return $this->members($workspaceId)->where('tenant_users.user_id', $userId)->first();
    }

    /** Whether this tenant membership is in the workspace. */
    public function has(string $workspaceId, string $tenantUserId): bool
    {
        return WorkspaceMember::query()->where('workspace_id', $workspaceId)->where('tenant_user_id', $tenantUserId)->exists();
    }

    /** The role of a user in the workspace while their tenant membership is ACTIVE, or null. */
    public function activeRoleOf(string $workspaceId, string $userId): ?string
    {
        $role = $this->members($workspaceId)
            ->where('tenant_users.user_id', $userId)
            ->where('tenant_users.status', 'ACTIVE')
            ->value('workspace_members.role');

        return $role === null ? null : (string) $role;
    }

    /** Owners of the workspace whose tenant membership is ACTIVE and not soft-deleted. */
    public function activeOwnerCount(string $workspaceId): int
    {
        return $this->members($workspaceId)
            ->where('workspace_members.role', WorkspaceMember::OWNER)
            ->where('tenant_users.status', 'ACTIVE')
            ->count();
    }

    /**
     * The members of a workspace with user_id and status of their live tenant membership, one statement.
     *
     * @return Builder<WorkspaceMember>
     */
    public function members(string $workspaceId): Builder
    {
        return WorkspaceMember::query()
            ->join('tenant_users', fn ($join) => $join->on('tenant_users.id', '=', 'workspace_members.tenant_user_id')->on('tenant_users.tenant_id', '=', 'workspace_members.tenant_id'))
            ->whereNull('tenant_users.deleted_at')
            ->where('workspace_members.workspace_id', $workspaceId)
            ->select(['workspace_members.*', 'tenant_users.user_id', 'tenant_users.status']);
    }

    private function tenantId(): string
    {
        return (string) $this->context->current();
    }
}
