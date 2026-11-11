<?php

namespace App\Modules\Organization\Infrastructure\Services;

use App\Shared\Contracts\DepartmentTree;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The tree is read with a recursive CTE on departments.parent_id (the schema has it already; the tree is shallow). The
 * two parts are joined with UNION, not UNION ALL, so a parent loop (A under B under A) ends as soon as no new id turns up.
 */
class RecursiveDepartmentTree implements DepartmentTree
{
    public function __construct(private readonly TenantContext $context) {}

    public function whereInSubtree(EloquentBuilder|QueryBuilder $query, string $column, string $departmentId): void
    {
        $tenantId = $this->context->current();
        if ($tenantId === null) {
            $query->whereRaw('false');

            return;
        }

        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        $subtree = $base->newQuery()->select('tree.id')->fromRaw(
            '(
                with recursive tree(id) as (
                    select id from departments where id = ? and tenant_id = ? and deleted_at is null
                    union
                    select d.id from departments d join tree t on d.parent_id = t.id
                    where d.tenant_id = ? and d.deleted_at is null
                )
                select id from tree
            ) as tree',
            [$departmentId, $tenantId, $tenantId],
        );

        $query->whereIn($column, $subtree);
    }
}
