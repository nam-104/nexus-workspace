<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;

/**
 * Who is in a project, read through tenant_users like WorkspaceRoster: the API names people by user_id, the table by
 * their tenant membership. Only the live tenant membership of a user counts; a member whose membership is not ACTIVE is
 * still listed, but holds no role. Runs inside the tenant context, which TenantScope and RLS hold to; the joins name the
 * tenant as well.
 */
final class ProjectRoster
{
    /** The member a user is in the project, by their live tenant membership whatever its status, or null. */
    public function member(string $projectId, string $userId): ?ProjectMember
    {
        return $this->members($projectId)->where('tenant_users.user_id', $userId)->first();
    }

    /** Whether this tenant membership is in the project. */
    public function has(string $projectId, string $tenantUserId): bool
    {
        return ProjectMember::query()->where('project_id', $projectId)->where('tenant_user_id', $tenantUserId)->exists();
    }

    /** The role of a user in the project while their tenant membership is ACTIVE, or null. */
    public function activeRoleOf(string $projectId, string $userId): ?string
    {
        $role = $this->members($projectId)
            ->where('tenant_users.user_id', $userId)
            ->where('tenant_users.status', 'ACTIVE')
            ->value('project_members.role');

        return $role === null ? null : (string) $role;
    }

    /**
     * activeRoleOf() for many projects in one statement. A project the user holds no role in is missing.
     *
     * @param  list<string>  $projectIds
     * @return array<string, string> project id => role
     */
    public function activeRolesOf(array $projectIds, string $userId): array
    {
        return $projectIds === [] ? [] : $this->people()
            ->whereIn('project_members.project_id', $projectIds)
            ->where('tenant_users.user_id', $userId)
            ->where('tenant_users.status', 'ACTIVE')
            ->pluck('project_members.role', 'project_members.project_id')
            ->all();
    }

    /**
     * The tenant membership of a user who can be given tasks of the project (an ACTIVE MANAGER or MEMBER of it), or null:
     * a VIEWER, someone outside the project and someone whose membership is not ACTIVE get none.
     */
    public function assignableMembershipId(string $projectId, string $userId): ?string
    {
        $id = $this->members($projectId)
            ->where('tenant_users.user_id', $userId)
            ->where('tenant_users.status', 'ACTIVE')
            ->whereIn('project_members.role', [ProjectMember::MANAGER, ProjectMember::MEMBER])
            ->value('project_members.tenant_user_id');

        return $id === null ? null : (string) $id;
    }

    /**
     * The members of a project with user_id and status of their live tenant membership, one statement.
     *
     * @return Builder<ProjectMember>
     */
    public function members(string $projectId): Builder
    {
        return $this->people()->where('project_members.project_id', $projectId);
    }

    /**
     * Narrows the members of the project's workspace (WorkspaceRoster::members) to who could be put in the project: the
     * ACTIVE ones who are not in it (what addMember takes).
     *
     * @param  Builder<WorkspaceMember>  $workspaceMembers
     */
    public function candidates(string $projectId, Builder $workspaceMembers): QueryBuilder
    {
        return $workspaceMembers
            ->where('tenant_users.status', 'ACTIVE')
            ->whereNotExists(fn (QueryBuilder $in) => $in->selectRaw('1')->from('project_members')
                ->whereColumn('project_members.tenant_id', 'tenant_users.tenant_id')
                ->whereColumn('project_members.tenant_user_id', 'tenant_users.id')
                ->where('project_members.project_id', $projectId))
            ->select('tenant_users.user_id')
            ->toBase();
    }

    /** @return Builder<ProjectMember> the members of every project of the tenant, by their live tenant membership */
    private function people(): Builder
    {
        return ProjectMember::query()
            ->join('tenant_users', fn (JoinClause $join) => $join->on('tenant_users.id', '=', 'project_members.tenant_user_id')->on('tenant_users.tenant_id', '=', 'project_members.tenant_id'))
            ->whereNull('tenant_users.deleted_at')
            ->select(['project_members.*', 'tenant_users.user_id', 'tenant_users.status']);
    }
}
