<?php

namespace App\Modules\Tenant\Infrastructure\Admin;

use App\Shared\Database\Query\ListQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Every tenant of the platform, read across tenants as the super-admin role (the one place a list may do that). Only
 * the routes under /admin, behind the platform-admin middleware, reach it.
 */
class AdminTenantQuery
{
    private const string ADMIN_CONNECTION = 'pgsql_admin';

    /**
     * @param  array<array-key, mixed>  $input  usually $request->query()
     * @return LengthAwarePaginator<int, mixed>
     */
    public function page(array $input): LengthAwarePaginator
    {
        $list = new ListQuery(
            sortable: ['name' => 'name', 'slug' => 'slug', 'created_at' => 'created_at'],
            filterable: ['status' => 'status', 'plan_code' => 'plan_code'],
            defaultSort: '-created_at',
        );

        $db = DB::connection(self::ADMIN_CONNECTION);
        $members = $db->table('tenant_users')
            ->selectRaw('count(*)')
            ->whereColumn('tenant_users.tenant_id', 'tenants.id')
            ->whereNull('tenant_users.deleted_at');

        $query = $db->table('tenants')
            ->select(['id', 'name', 'slug', 'status', 'plan_code', 'created_at'])
            ->selectSub($members, 'member_count');

        return $list->paginate($query, $input);
    }
}
