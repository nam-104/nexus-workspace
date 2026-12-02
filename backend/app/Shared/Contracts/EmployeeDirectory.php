<?php

namespace App\Shared\Contracts;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Which employees exist. Implemented by the HRM module, asked by modules that may not read the employees table.
 *
 * Runs inside a tenant context; an employee of another tenant is as unknown as a made-up id.
 */
interface EmployeeDirectory
{
    /**
     * Of the given ids, the ones that belong to an employee who has not been soft-deleted, one statement.
     *
     * @param  list<string>  $employeeIds
     * @return list<string>
     */
    public function existingIds(array $employeeIds): array;

    /**
     * Keeps only the rows whose $column is an employee who has not been soft-deleted, in one statement (a subquery; the
     * rows can still be counted and paged).
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  string  $column  a column of the query, "table.column" or "column"
     */
    public function whereExist(EloquentBuilder|QueryBuilder $query, string $column): void;
}
