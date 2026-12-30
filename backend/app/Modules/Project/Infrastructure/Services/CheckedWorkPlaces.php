<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Application\Projects\ProjectAccess;
use App\Modules\Project\Application\Tasks\TaskAccess;
use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Exceptions\BusinessException;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;

/**
 * WorkPlaces by the rules the module has already: TaskAccess and ProjectAccess say who sees what, the rosters who is what.
 */
final class CheckedWorkPlaces implements WorkPlaces
{
    public function __construct(
        private readonly TaskReader $tasks,
        private readonly TaskAccess $taskAccess,
        private readonly ProjectAccess $projectAccess,
        private readonly ProjectRoster $roster,
        private readonly WorkspaceRoster $workspaces,
        private readonly DataScopeFilter $scope,
        private readonly PermissionChecker $permissions,
    ) {}

    public function task(Request $request, string $taskId): WorkPlace
    {
        $task = $this->tasks->find($taskId) ?? throw (new ModelNotFoundException)->setModel(Task::class);
        $this->taskAccess->forView($request, $task);

        return new WorkPlace($task->project_id, $task->id);
    }

    public function project(Request $request, string $projectId): WorkPlace
    {
        $project = Project::query()->findOrFail($projectId);
        $this->projectAccess->forView($request, $project);

        return new WorkPlace($project->id);
    }

    public function narrowToSeenTasks(Request $request, EloquentBuilder|QueryBuilder $query, string $taskIdColumn): void
    {
        if ($this->scope->coversTenant($request, 'task.view')) {
            return;
        }
        $seen = Task::withTrashed()->whereColumn('tasks.id', $taskIdColumn);
        $this->scope->apply($seen, $request, 'task.view', ScopeColumns::tasks());

        $query->where(fn (EloquentBuilder|QueryBuilder $shown) => $shown->whereNull($taskIdColumn)->orWhereExists($seen->toBase()));
    }

    public function narrowToSeenPlaces(Request $request, EloquentBuilder|QueryBuilder $query, string $projectIdColumn, string $taskIdColumn): void
    {
        $this->narrowPlaces($query, $projectIdColumn, $taskIdColumn, fn (EloquentBuilder $rows, string $permission, ScopeColumns $columns) => $this->scope->apply($rows, $request, $permission, $columns));
    }

    public function narrowToPlacesSeenBy(string $userId, EloquentBuilder|QueryBuilder $query, string $projectIdColumn, string $taskIdColumn): void
    {
        $this->narrowPlaces($query, $projectIdColumn, $taskIdColumn, fn (EloquentBuilder $rows, string $permission, ScopeColumns $columns) => $this->scope->applyForUser($rows, $userId, $permission, $columns));
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  Closure(EloquentBuilder<*>, string, ScopeColumns): void  $narrow  to what the person sees with a permission
     */
    private function narrowPlaces(EloquentBuilder|QueryBuilder $query, string $projectIdColumn, string $taskIdColumn, Closure $narrow): void
    {
        $live = Project::query()->whereColumn('projects.id', $projectIdColumn);
        $project = $live->clone();
        $narrow($project, 'project.view', ScopeColumns::projects());
        $task = Task::query()->whereColumn('tasks.id', $taskIdColumn);
        $narrow($task, 'task.view', ScopeColumns::tasks());

        $query->whereExists($live->toBase())->where(fn (EloquentBuilder|QueryBuilder $seen) => $seen
            ->where(fn (EloquentBuilder|QueryBuilder $itself) => $itself->whereNull($taskIdColumn)->whereExists($project->toBase()))
            ->orWhereExists($task->toBase()));
    }

    public function seesEveryTask(Request $request, WorkPlace $place): bool
    {
        // Asked about a task that is nobody's: OWN does not reach it.
        return $this->scope->covers($request, 'task.view', new Task(['project_id' => $place->projectId]));
    }

    public function namesOfTasks(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        return Task::withTrashed()->whereKey($taskIds)->get(['id', 'code', 'title'])
            ->mapWithKeys(fn (Task $task): array => [$task->id => ['code' => $task->code, 'title' => $task->title]])
            ->all();
    }

    public function namesOfProjects(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        return Project::withTrashed()->whereKey($projectIds)->get(['id', 'code', 'name'])
            ->mapWithKeys(fn (Project $project): array => [$project->id => ['code' => $project->code, 'name' => $project->name]])
            ->all();
    }

    public function mayContribute(Request $request, WorkPlace $place): bool
    {
        return $this->roster->activeRoleOf($place->projectId, self::callerId($request)) !== ProjectMember::VIEWER
            || $this->scope->coversTenant($request, $place->taskId === null ? 'project.update' : 'task.update')
            || $this->ownsWorkspace($request, $place);
    }

    public function manages(Request $request, WorkPlace $place): bool
    {
        return $this->roster->activeRoleOf($place->projectId, self::callerId($request)) === ProjectMember::MANAGER
            || $this->ownsWorkspace($request, $place);
    }

    public function peopleAt(WorkPlace $place, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $found = [];
        $members = $this->roster->members($place->projectId)->whereIn('tenant_users.user_id', $userIds)->where('tenant_users.status', 'ACTIVE')->get();
        $owners = $this->workspaces->members($this->workspaceIdOf($place))->whereIn('tenant_users.user_id', $userIds)
            ->where('tenant_users.status', 'ACTIVE')->where('workspace_members.role', WorkspaceMember::OWNER)->get();
        foreach ([...$members, ...$owners] as $person) {
            $found[(string) $person->user_id] = $person->tenant_user_id;
        }

        return $found;
    }

    public function viewersAt(WorkPlace $place, array $userIds): array
    {
        $people = $this->peopleAt($place, $userIds);
        if ($people === []) {
            return [];
        }
        $task = $place->taskId === null ? null : Task::query()->findOrFail($place->taskId);

        // These people are what PARTICIPANT reaches; OWN reaches the tasks they made or have, and no project.
        return array_filter($people, fn (string $membership, string $user): bool => match ($this->permissions->scope($user, $task === null ? 'project.view' : 'task.view')) {
            DataScope::Tenant, DataScope::Participant => true,
            DataScope::Own => $task !== null && ($task->created_by === $user || $task->assignee_tenant_user_id === $membership),
            default => false,
        }, ARRAY_FILTER_USE_BOTH);
    }

    public function followersOf(string $projectId, array $taskIds, array $alsoUserIds = []): array
    {
        if (Project::query()->whereKey($projectId)->doesntExist()) {
            return [];
        }
        $tasks = Task::withTrashed()
            ->leftJoin('tenant_users', fn (JoinClause $join) => $join->on('tenant_users.id', '=', 'tasks.assignee_tenant_user_id')->on('tenant_users.tenant_id', '=', 'tasks.tenant_id'))
            ->where('tasks.project_id', $projectId)->whereIn('tasks.id', $taskIds)
            ->distinct()->toBase()->get(['tasks.created_by', 'tenant_users.user_id']);
        $users = array_values(array_unique(array_filter([...$tasks->pluck('created_by'), ...$tasks->pluck('user_id'), ...$alsoUserIds], is_string(...))));
        $there = $this->peopleAt(new WorkPlace($projectId), $users);

        // Whoever made or has a task sees it by any scope of task.view, once they are in the project; by TENANT also outside it.
        return array_values(array_filter($users, function (string $user) use ($there): bool {
            $scope = $this->permissions->scope($user, 'task.view');

            return $scope === DataScope::Tenant || ($scope !== null && isset($there[$user]));
        }));
    }

    public function assignedTasksDueOn(string $date): array
    {
        $rows = Task::query()
            ->join('tenant_users', fn (JoinClause $join) => $join->on('tenant_users.id', '=', 'tasks.assignee_tenant_user_id')->on('tenant_users.tenant_id', '=', 'tasks.tenant_id'))
            ->join('projects', fn (JoinClause $join) => $join->on('projects.id', '=', 'tasks.project_id')->on('projects.tenant_id', '=', 'tasks.tenant_id'))
            ->whereNull('tenant_users.deleted_at')->where('tenant_users.status', 'ACTIVE')
            ->whereNull('projects.deleted_at')->where('projects.status', '!=', ProjectStatus::ARCHIVED)
            ->where('tasks.due_date', $date)->whereNotIn('tasks.status', Task::FINISHED)
            ->orderBy('tasks.id')->toBase()
            ->get(['tasks.id', 'tasks.project_id', 'tenant_users.user_id', 'tenant_users.id as membership_id']);

        $found = [];
        foreach ($rows->groupBy('user_id') as $userId => $theirs) {
            $seen = Task::query()->whereKey($theirs->pluck('id')->all());
            $this->scope->applyForUser($seen, (string) $userId, 'task.view', ScopeColumns::tasks());
            foreach ($theirs->whereIn('id', $seen->pluck('tasks.id')->all()) as $task) {
                $found[] = ['project_id' => (string) $task->project_id, 'task_id' => (string) $task->id, 'user_id' => (string) $userId, 'membership_id' => (string) $task->membership_id];
            }
        }

        return $found;
    }

    public function hold(WorkPlace $place): void
    {
        // Project first, then the task, like ManageTasks.
        $project = Project::query()->whereKey($place->projectId)->sharedLock()->firstOrFail();
        if ($project->status === ProjectStatus::ARCHIVED) {
            throw new BusinessException('project_archived', 'This project is archived. Restore it first.', 409);
        }
        if ($place->taskId !== null) {
            Task::query()->whereKey($place->taskId)->sharedLock()->firstOrFail();
        }
    }

    private function ownsWorkspace(Request $request, WorkPlace $place): bool
    {
        return $this->workspaces->activeRoleOf($this->workspaceIdOf($place), self::callerId($request)) === WorkspaceMember::OWNER;
    }

    /** The place was checked, so its project is live; gone in between is a 404 like any other. */
    private function workspaceIdOf(WorkPlace $place): string
    {
        return Project::query()->findOrFail($place->projectId)->workspace_id;
    }

    private static function callerId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
