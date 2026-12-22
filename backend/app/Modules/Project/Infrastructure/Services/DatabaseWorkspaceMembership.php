<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Shared\Contracts\WorkspaceMembership;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * workspace_members joined to workspaces and tenant_users: a soft-deleted workspace counts for nobody, and neither does a
 * member whose tenant membership is soft-deleted or not ACTIVE. The tenant is in every statement besides RLS.
 */
class DatabaseWorkspaceMembership implements WorkspaceMembership
{
    public function __construct(private readonly TenantContext $context) {}

    public function workspaceIdsOf(string $userId): array
    {
        $tenantId = $this->context->current();
        if ($tenantId === null) {
            return [];
        }

        return array_values(array_map('strval', DB::query()
            ->from('workspace_members')
            ->join('workspaces', fn ($join) => $join->on('workspaces.id', '=', 'workspace_members.workspace_id')->on('workspaces.tenant_id', '=', 'workspace_members.tenant_id'))
            ->join('tenant_users', fn ($join) => $join->on('tenant_users.id', '=', 'workspace_members.tenant_user_id')->on('tenant_users.tenant_id', '=', 'workspace_members.tenant_id'))
            ->where('workspace_members.tenant_id', $tenantId)
            ->where('tenant_users.user_id', $userId)
            ->where('tenant_users.status', 'ACTIVE')
            ->whereNull('tenant_users.deleted_at')
            ->whereNull('workspaces.deleted_at')
            ->pluck('workspace_members.workspace_id')
            ->all()));
    }
}
