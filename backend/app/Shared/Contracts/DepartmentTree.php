<?php

namespace App\Shared\Contracts;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The department tree of the current tenant (departments.parent_id). Implemented by the Organization module.
 */
interface DepartmentTree
{
    /**
     * Keeps only the rows whose $column is the department or one of the departments below it, at any depth, in one
     * statement (a recursive subquery; no ids travel through PHP). A soft-deleted department is not in the tree, nor
     * is anything reachable only through it; an unknown or foreign id keeps nothing. A parent loop ends by itself.
     * Runs inside a tenant context; without one nothing is kept.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  string  $column  a column of the query, "table.column" or "column"
     */
    public function whereInSubtree(EloquentBuilder|QueryBuilder $query, string $column, string $departmentId): void;

    /**
     * The same set as whereInSubtree, as a list of ids, in one statement. For checking records one by one: the caller
     * asks once and keeps the answer for the rest of the request.
     *
     * @return list<string>
     */
    public function subtreeIds(string $departmentId): array;
}
