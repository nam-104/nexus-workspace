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
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
