<?php

namespace App\Modules\Project\Infrastructure\Services;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Who is in a project, read through tenant_users like WorkspaceRoster: only the live tenant membership of a user counts,
 * and a member whose membership is not ACTIVE holds no role. Runs inside the tenant context, which RLS holds to; the
 * joins name the tenant as well.
 */
final class ProjectRoster
{
    /** The role of a user in the project while their tenant membership is ACTIVE, or null. */
    public function activeRoleOf(string $projectId, string $userId): ?string
    {
        $role = DB::table('project_members')
            ->join('tenant_users', fn (JoinClause $join) => $join->on('tenant_users.id', '=', 'project_members.tenant_user_id')->on('tenant_users.tenant_id', '=', 'project_members.tenant_id'))
            ->where('project_members.project_id', $projectId)
            ->where('tenant_users.user_id', $userId)
            ->where('tenant_users.status', 'ACTIVE')
            ->whereNull('tenant_users.deleted_at')
            ->value('project_members.role');

        return $role === null ? null : (string) $role;
    }
}
