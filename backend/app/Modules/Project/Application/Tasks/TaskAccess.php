<?php

namespace App\Modules\Project\Application\Tasks;

use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Project\Infrastructure\Services\ProjectRoster;
use App\Modules\Project\Infrastructure\Services\TaskReader;
use App\Modules\Project\Infrastructure\Services\WorkspaceRoster;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Exceptions\BusinessException;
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

        if ($this->scope->coversTenant($request, 'task.create')) {
            return $project;
        }
        $caller = $this->callerId($request);
        $probe = new Task(['project_id' => $project->id]);
        $probe->created_by = $caller;
        $this->require($this->scope->covers($request, 'task.create', $probe) && $this->mayChange($project, $caller));

        return $project;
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
        $this->require($this->scope->covers($request, 'task.update', $task));
        if ($this->scope->coversTenant($request, 'task.update')) {
            return;
        }
        $this->require($this->mayChange($this->projectOf($task), $this->callerId($request)));
    }

    /** May the caller delete this task (task.delete)? A MEMBER only one they made. */
    public function forDelete(Request $request, Task $task): void
    {
        $this->require($this->scope->covers($request, 'task.delete', $task));
        if ($this->scope->coversTenant($request, 'task.delete')) {
            return;
        }
        $caller = $this->callerId($request);
        $project = $this->projectOf($task);
        $role = $this->projects->activeRoleOf($project->id, $caller);
        $this->require($role === ProjectMember::MANAGER
            || ($role === ProjectMember::MEMBER && $task->created_by === $caller)
            || $this->ownsWorkspace($project, $caller));
    }

    /** A MANAGER or MEMBER of the project, or an OWNER of its workspace. */
    private function mayChange(Project $project, string $caller): bool
    {
        return in_array($this->projects->activeRoleOf($project->id, $caller), [ProjectMember::MANAGER, ProjectMember::MEMBER], true)
            || $this->ownsWorkspace($project, $caller);
    }

    private function ownsWorkspace(Project $project, string $caller): bool
    {
        return $this->workspaces->activeRoleOf($project->workspace_id, $caller) === WorkspaceMember::OWNER;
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
