<?php

namespace App\Shared\Contracts;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

/**
 * What of a table the caller of a request may reach with a permission, from the scope the permission was given
 * (role_permissions.data_scope). Implemented by the Authorization module; business modules call it from their list
 * endpoints and when they check one record.
 *
 * Both methods answer the same question and must agree: a record is in the filtered query exactly when covers() is true.
 * Runs inside a tenant context. Nothing is reached by: an integration token, a request without a caller or tenant,
 * someone who does not hold the permission, and (for OWN and DEPARTMENT) someone with no employee or no department.
 */
interface DataScopeFilter
{
    /**
     * Narrows the query to the rows the caller may reach.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    public function apply(EloquentBuilder|QueryBuilder $query, Request $request, string $permission, ScopeColumns $columns): void;

    /**
     * apply() for a person named by id, when there is no request of theirs (a job). Not cached, like coversForUser().
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    public function applyForUser(EloquentBuilder|QueryBuilder $query, string $userId, string $permission, ScopeColumns $columns): void;

    public function covers(Request $request, string $permission, ScopedRecord $record): bool;

    /**
     * Same answer as covers() for a person named by id, when there is no request of theirs (a public route that acts for
     * someone who is not the caller, such as a person who accepts an invitation and the person who sent it). Not cached:
     * it is asked once, for the moment it is asked. False without a tenant context.
     */
    public function coversForUser(string $userId, string $permission, ScopedRecord $record): bool;

    /**
     * True when the caller reaches the whole workspace with the permission (scope TENANT, which an owner has for every
     * permission): for rules that need more than "this record is in my scope", such as who may create a root.
     * False for DEPARTMENT and OWN, and for everything that reaches nothing (see above).
     */
    public function coversTenant(Request $request, string $permission): bool;
}
