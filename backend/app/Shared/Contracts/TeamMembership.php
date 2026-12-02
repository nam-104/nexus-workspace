<?php

namespace App\Shared\Contracts;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Who is in which team, for the TEAM data scope. Implemented by the Organization module.
 *
 * Runs inside a tenant context; without one nothing is found. A soft-deleted team counts for nobody. Called on every
 * request that narrows by TEAM; the answers are never cached across requests.
 */
interface TeamMembership
{
    /**
     * The teams an employee is in, one statement. Unknown employee, no team: an empty list.
     *
     * @return list<string>
     */
    public function teamIdsOf(string $employeeId): array;

    /**
     * Everybody who is in at least one of the teams (the employee themself included, when they are), one statement.
     * For checking records one by one: the caller asks once and keeps the answer for the rest of the request.
     *
     * @param  list<string>  $teamIds
     * @return list<string>
     */
    public function memberIdsOf(array $teamIds): array;

    /**
     * Keeps only the rows whose $column is an employee in at least one of the teams, in one statement (a subquery; no
     * ids travel through PHP). No teams keeps nothing.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  string  $column  a column of the query, "table.column" or "column"
     * @param  list<string>  $teamIds
     */
    public function whereEmployeeInTeams(EloquentBuilder|QueryBuilder $query, string $column, array $teamIds): void;
}
