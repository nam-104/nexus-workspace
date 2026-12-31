<?php

namespace App\Modules\Project\Application\Tasks;

use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Shared\Database\Query\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The filters of the task list. The plain ones (project, column, parent, status, priority, assignee, creator) go to
 * ListQuery; filter[label_id] asks for the tasks that carry a label; filter[sprint_id] for those of a sprint, or with "none" for those of none; filter[q] is a search in the title and the code (ILIKE). Every filter only narrows the query, which the scope of task.view has
 * already narrowed: a search never reaches a task outside it. ILIKE is not LEAKPROOF, so under RLS no index serves it:
 * with PARTICIPANT and OWN the project index narrows first, with TENANT it reads the tenant's tasks (backlog).
 */
final class TaskSearch
{
    private const MAX_QUERY = 100;

    /** filter[sprint_id] for the tasks in no sprint. */
    private const BACKLOG = 'none';

    public static function listing(): ListQuery
    {
        // Columns with their table: TaskReader joins tenant_users, which has columns of the same names.
        return new ListQuery(
            sortable: ['position' => 'tasks.position', 'number' => 'tasks.number', 'title' => 'tasks.title', 'status' => 'tasks.status', 'due_date' => 'tasks.due_date', 'created_at' => 'tasks.created_at', 'updated_at' => 'tasks.updated_at'],
            filterable: ['project_id' => 'tasks.project_id', 'column_id' => 'tasks.column_id', 'parent_task_id' => 'tasks.parent_task_id', 'status' => 'tasks.status', 'priority' => 'tasks.priority', 'assignee_id' => 'tenant_users.user_id', 'created_by' => 'tasks.created_by'],
            defaultSort: '-created_at',
            tieBreaker: 'tasks.id',
        );
    }

    /** The filters the board takes besides those of apply(): it has its own order and no pages. */
    public static function board(): ListQuery
    {
        return new ListQuery(
            sortable: [],
            filterable: ['status' => 'tasks.status', 'priority' => 'tasks.priority', 'assignee_id' => 'tenant_users.user_id', 'created_by' => 'tasks.created_by'],
            tieBreaker: 'tasks.id',
        );
    }

    /**
     * Checks the filters, narrows the query by filter[q], filter[label_id] and filter[sprint_id] and returns the query string without them, for ListQuery.
     *
     * @param  Builder<Task>  $query
     * @return array<array-key, mixed>
     */
    public function apply(Builder $query, Request $request): array
    {
        Validator::make($request->query(), [
            'filter.q' => ['string', 'max:'.self::MAX_QUERY],
            'filter.project_id' => ['uuid'],
            'filter.column_id' => ['uuid'],
            'filter.parent_task_id' => ['uuid'],
            'filter.label_id' => ['uuid'],
            'filter.sprint_id' => [Rule::when(($request->query('filter')['sprint_id'] ?? null) !== self::BACKLOG, ['uuid'])],
            'filter.assignee_id' => ['uuid'],
            'filter.created_by' => ['uuid'],
            'filter.status' => [Rule::in(Task::STATUSES)],
            'filter.priority' => [Rule::in(Task::PRIORITIES)],
        ])->validate();

        $input = $request->query();
        $filter = is_array($input['filter'] ?? null) ? $input['filter'] : [];

        if (is_string($filter['q'] ?? null) && $filter['q'] !== '') {
            // % and _ and the escape character of LIKE are plain characters in a search, not wildcards.
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filter['q']).'%';
            $query->where(fn (Builder $match) => $match->where('tasks.title', 'ilike', $like)->orWhere('tasks.code', 'ilike', $like));
        }

        if (is_string($filter['label_id'] ?? null)) {
            $label = $filter['label_id'];
            $query->whereExists(fn (QueryBuilder $has) => $has->selectRaw('1')->from('task_labels')
                ->whereColumn('task_labels.tenant_id', 'tasks.tenant_id')
                ->whereColumn('task_labels.task_id', 'tasks.id')
                ->where('task_labels.label_id', $label));
        }

        if (is_string($filter['sprint_id'] ?? null)) {
            $query->where('tasks.sprint_id', $filter['sprint_id'] === self::BACKLOG ? null : $filter['sprint_id']);
        }

        unset($filter['q'], $filter['label_id'], $filter['sprint_id']);
        if ($filter === []) {
            unset($input['filter']);
        } elseif (array_key_exists('filter', $input)) {
            $input['filter'] = $filter;
        }

        return $input;
    }
}
