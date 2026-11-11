<?php

namespace App\Modules\Organization\Infrastructure\Services;

use App\Shared\Contracts\DepartmentTree;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The tree is read with a recursive CTE on departments.parent_id (the schema has it already; the tree is shallow). The
 * two parts are joined with UNION, not UNION ALL, so a parent loop (A under B under A) ends as soon as no new id turns up.
 *
 * It needs the statistics of departments and employees to be current: with none (a table just bulk-loaded, before the
 * autovacuum has analysed it) PostgreSQL guesses a recursive CTE gives about ten rows and joins it by nested loops, which
 * took 0.8 s for 10,000 employees under a department with 3,906 below it; with statistics the same query takes 8 ms
 * (docs/evidence/P1-11/index.md). Run ANALYZE after a bulk import.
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

        $query->whereIn($column, $this->subtree($base->newQuery(), $departmentId, $tenantId));
    }

    public function subtreeIds(string $departmentId): array
    {
        $tenantId = $this->context->current();
        if ($tenantId === null) {
            return [];
        }

        return array_values(array_map('strval', $this->subtree(DB::query(), $departmentId, $tenantId)->pluck('id')->all()));
    }

    private function subtree(QueryBuilder $base, string $departmentId, string $tenantId): QueryBuilder
    {
        return $base->select('tree.id')->fromRaw(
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
    }
}
