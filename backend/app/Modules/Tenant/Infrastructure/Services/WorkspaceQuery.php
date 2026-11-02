<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use Illuminate\Support\Facades\DB;

/**
 * The workspaces a user belongs to, through the database function list_user_tenants. The function runs with the
 * privileges of its owner (it must see memberships before any tenant is chosen) and is limited to the user it is
 * given, so it can only ever return that user's own memberships.
 */
class WorkspaceQuery
{
    /**
     * @return list<array{id: string, name: string, slug: string, status: string, membership_status: string, is_owner: bool}>
     */
    public function forUser(string $userId): array
    {
        $workspaces = [];

        foreach (DB::select('select tenant_id, name, slug, tenant_status, membership_status, is_owner from list_user_tenants(?) order by name, tenant_id', [$userId]) as $row) {
            $columns = (array) $row;

            $workspaces[] = [
                'id' => (string) $columns['tenant_id'],
                'name' => (string) $columns['name'],
                'slug' => (string) $columns['slug'],
                'status' => (string) $columns['tenant_status'],
                'membership_status' => (string) $columns['membership_status'],
                'is_owner' => (bool) $columns['is_owner'],
            ];
        }

        return $workspaces;
    }
}
