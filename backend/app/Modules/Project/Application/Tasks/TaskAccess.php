<?php

namespace App\Modules\Project\Application\Tasks;

use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Project\Infrastructure\Services\ProjectRoster;
use App\Modules\Project\Infrastructure\Services\TaskReader;
use App\Modules\Project\Infrastructure\Services\WorkspaceRoster;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Exceptions\BusinessException;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * What the task.* scope of the caller, and their role, allow on the task or the project a request names. The route has
 * already checked that the caller holds the permission; here it is a question of which tasks, and of the role.
 *
 * - TENANT: every task of the tenant, whatever the caller's role (or none).
 * - OWN and PARTICIPANT: the tasks the scope reaches (DataScopeEvaluator). Looking needs no more. Anything else needs a
 *   role that may: an OWNER of the project's workspace or the project's MANAGER may do everything; a MEMBER may create
 *   tasks and change any task of the project, but delete only the ones they made; a VIEWER only looks.
 *
 * Refusals are the same 403 the permission middleware gives. Whether the project is archived is the use case's question,
 * asked under its lock.
 */
final class TaskAccess
{
    public function __construct(
        private readonly DataScopeFilter $scope,
        private readonly ProjectRoster $projects,
        private readonly WorkspaceRoster $workspaces,
        private readonly TaskReader $reader,
    ) {}

    /**
     * May the caller make a task in this project? The project must be there and live (422 otherwise); the task they
     * would make must lie in their scope (with OWN: a task they make, in a project they reach) and their role must allow.
     */
    public function forCreate(Request $request, string $projectId): Project
    {
        $project = Project::query()->find($projectId)
            ?? throw new BusinessException('project_not_found', 'The project does not exist.', 422);

        $caller = $this->callerId($request);
        $this->require($this->mayCreateIn($request, $project, fn () => $this->worksOn($project, $caller)));

        return $project;
    }

    /** @param  Closure(): bool  $works  is the caller a MANAGER or MEMBER of the project or an OWNER of its workspace, asked only when it decides */
    public function mayCreateIn(Request $request, Project $project, Closure $works): bool
    {
        if ($this->scope->coversTenant($request, 'task.create')) {
            return true;
        }
        $probe = new Task(['project_id' => $project->id]);
        $probe->created_by = $this->callerId($request);

        return $this->scope->covers($request, 'task.create', $probe) && $works();
    }

    /**
     * A subtask can only be made under a task the caller sees (task.view). One they do not see gets the answer of one that
     * does not exist; whether it can be a parent at all is ManageTasks' question.
     */
    public function forParent(Request $request, string $parentId): void
    {
        $parent = $this->reader->find($parentId);
        if ($parent === null || ! $this->scope->covers($request, 'task.view', $parent)) {
            throw ManageTasks::parentInvalid();
        }
    }

    /**
     * A card can only be put after one the caller sees (task.view). One they do not see gets the answer of one that does
     * not exist; whether it is in the column is MoveTask's question, asked under its lock.
     */
    public function forAnchor(Request $request, string $afterId): void
    {
        $after = $this->reader->find($afterId);
        if ($after === null || ! $this->scope->covers($request, 'task.view', $after)) {
            throw new BusinessException('task_anchor_invalid', 'The task to put it after does not exist.', 422);
        }
    }

    /** May the caller look at this task (task.view)? */
    public function forView(Request $request, Task $task): void
    {
        $this->require($this->scope->covers($request, 'task.view', $task));
    }

    /** May the caller change this task: its fields, its status, its place on the board or who it is given to (task.update)? */
    public function forUpdate(Request $request, Task $task): void
    {
        $this->require($this->mayUpdate($request, $task, fn () => $this->worksOn($this->projectOf($task), $this->callerId($request))));
    }

    /** May the caller delete this task (task.delete)? A MEMBER only one they made. */
    public function forDelete(Request $request, Task $task): void
    {
        $caller = $this->callerId($request);
        $this->require($this->mayDelete($request, $task, function () use ($task, $caller): array {
            $project = $this->projectOf($task);

            return [$this->projects->activeRoleOf($project->id, $caller), $this->workspaces->activeRoleOf($project->workspace_id, $caller)];
        }));
    }

    /**
     * Puts on each task what the caller may do with it (Task::$abilities), by the very rules of forUpdate and forDelete,
     * and as its project allows: the tasks of an archived project do not change. `update` stands for everything that asks
     * task.update: the fields, the status, the place on the board, the sprint, the assignee and the labels. The projects
     * and the roles of the caller are read once for all the tasks.
     *
     * @param  array<array-key, Task>  $tasks
     */
    public function tell(Request $request, array $tasks): void
    {
        if ($tasks === []) {
            return;
        }
        $caller = $this->callerId($request);
        $ids = array_values(array_unique(array_map(fn (Task $task) => $task->project_id, $tasks)));
        $projects = Project::query()->whereIn('id', $ids)->get()->keyBy('id');
        $inProject = $this->projects->activeRolesOf($ids, $caller);
        $inWorkspace = $this->workspaces->activeRolesOf(array_values(array_unique($projects->map(fn (Project $project) => $project->workspace_id)->all())), $caller);

        foreach ($tasks as $task) {
            $project = $projects->get($task->project_id);
            $live = $project !== null && $project->status !== ProjectStatus::ARCHIVED;
            $roles = [$inProject[$task->project_id] ?? null, $project === null ? null : $inWorkspace[$project->workspace_id] ?? null];
            $task->abilities = [
                'update' => $live && $this->mayUpdate($request, $task, fn () => self::works(...$roles)),
                'delete' => $live && $this->mayDelete($request, $task, fn () => $roles),
            ];
        }
    }

    /** Does work in the project: a MANAGER or MEMBER of it, or an OWNER of its workspace. */
    public static function works(?string $inProject, ?string $inWorkspace): bool
    {
        return in_array($inProject, [ProjectMember::MANAGER, ProjectMember::MEMBER], true) || $inWorkspace === WorkspaceMember::OWNER;
    }

    /** @param  Closure(): bool  $works  asked only when it decides */
    private function mayUpdate(Request $request, Task $task, Closure $works): bool
    {
        return $this->scope->coversTenant($request, 'task.update')
            || ($this->scope->covers($request, 'task.update', $task) && $works());
    }

    /** @param  Closure(): array{string|null, string|null}  $roles  the caller's in the project and in its workspace, asked only when they decide */
    private function mayDelete(Request $request, Task $task, Closure $roles): bool
    {
        if ($this->scope->coversTenant($request, 'task.delete')) {
            return true;
        }
        if (! $this->scope->covers($request, 'task.delete', $task)) {
            return false;
        }
        [$inProject, $inWorkspace] = $roles();

        return $inProject === ProjectMember::MANAGER
            || ($inProject === ProjectMember::MEMBER && $task->created_by === $this->callerId($request))
            || $inWorkspace === WorkspaceMember::OWNER;
    }

    private function worksOn(Project $project, string $caller): bool
    {
        return self::works($this->projects->activeRoleOf($project->id, $caller), $this->workspaces->activeRoleOf($project->workspace_id, $caller));
    }

    /** The task was read by TaskReader, so its project is live; gone in between is a 404 like any other. */
    private function projectOf(Task $task): Project
    {
        return Project::query()->findOrFail($task->project_id);
    }

    private function callerId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    private function require(bool $allowed): void
    {
        if (! $allowed) {
            throw new AuthorizationException;
        }
    }
}
