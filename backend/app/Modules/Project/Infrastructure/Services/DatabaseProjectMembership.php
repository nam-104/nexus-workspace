<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Shared\Contracts\ProjectMembership;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The union of two ways into a project: a row in project_members, and a row as OWNER in workspace_members of the project's
 * workspace. Both go through tenant_users (ACTIVE, not soft-deleted) and skip soft-deleted projects and workspaces. One
 * statement; the tenant is in every part of it besides RLS.
 */
class DatabaseProjectMembership implements ProjectMembership
{
    public function __construct(private readonly TenantContext $context) {}

    public function projectIdsOf(string $userId): array
    {
        $tenantId = $this->context->current();
        if ($tenantId === null) {
            return [];
        }

        $asMember = DB::query()
            ->from('project_members')
            ->join('projects', fn (JoinClause $join) => $join->on('projects.id', '=', 'project_members.project_id')->on('projects.tenant_id', '=', 'project_members.tenant_id'))
            ->select('projects.id')
            ->where('project_members.tenant_id', $tenantId);
        $this->activeUser($asMember, 'project_members', $userId);
        $this->liveProjectAndWorkspace($asMember);

        $asOwner = DB::query()
            ->from('workspace_members')
            ->join('projects', fn (JoinClause $join) => $join->on('projects.workspace_id', '=', 'workspace_members.workspace_id')->on('projects.tenant_id', '=', 'workspace_members.tenant_id'))
            ->select('projects.id')
            ->where('workspace_members.tenant_id', $tenantId)
            ->where('workspace_members.role', 'OWNER');
        $this->activeUser($asOwner, 'workspace_members', $userId);
        $this->liveProjectAndWorkspace($asOwner);

        // UNION (not UNION ALL): a project reached both ways is listed once.
        return array_values(array_map('strval', $asMember->union($asOwner)->pluck('id')->all()));
    }

    /** The member row of $table belongs to the user through a live, ACTIVE tenant membership. */
    private function activeUser(Builder $query, string $table, string $userId): void
    {
        $query->join('tenant_users', fn (JoinClause $join) => $join->on('tenant_users.id', '=', "{$table}.tenant_user_id")->on('tenant_users.tenant_id', '=', "{$table}.tenant_id"))
            ->where('tenant_users.user_id', $userId)
            ->where('tenant_users.status', 'ACTIVE')
            ->whereNull('tenant_users.deleted_at');
    }

    private function liveProjectAndWorkspace(Builder $query): void
    {
        $query->join('workspaces', fn (JoinClause $join) => $join->on('workspaces.id', '=', 'projects.workspace_id')->on('workspaces.tenant_id', '=', 'projects.tenant_id'))
            ->whereNull('projects.deleted_at')
            ->whereNull('workspaces.deleted_at');
    }
}
