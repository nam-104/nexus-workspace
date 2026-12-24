<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;

/**
 * How tasks are read for the API: the live tasks of live projects only (a task of a soft-deleted project is gone for
 * everybody, whatever their scope), with the user id of the assignee (assignee_id) read through tenant_users in the same
 * statement, and their labels by name (one more statement, however many tasks). Runs inside the tenant context, which TenantScope and RLS hold to; the join and the sub-query name the
 * tenant as well. Columns are written with their table, as tenant_users has columns of the same names.
 */
final class TaskReader
{
    /**
     * @return Builder<Task>
     */
    public function query(): Builder
    {
        return Task::query()
            ->with('labels')
            ->leftJoin('tenant_users', fn (JoinClause $join) => $join->on('tenant_users.id', '=', 'tasks.assignee_tenant_user_id')->on('tenant_users.tenant_id', '=', 'tasks.tenant_id'))
            ->whereExists(fn (QueryBuilder $live) => $live->selectRaw('1')->from('projects')
                ->whereColumn('projects.id', 'tasks.project_id')
                ->whereColumn('projects.tenant_id', 'tasks.tenant_id')
                ->whereNull('projects.deleted_at'))
            ->select(['tasks.*', 'tenant_users.user_id as assignee_id']);
    }

    /** The task, or null when it is missing, deleted, of another tenant or of a deleted project. */
    public function find(string $id): ?Task
    {
        return $this->query()->where('tasks.id', $id)->first();
    }
}
