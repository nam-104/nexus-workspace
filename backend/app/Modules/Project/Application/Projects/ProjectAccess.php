<?php

namespace App\Modules\Project\Application\Projects;

use App\Modules\Project\Application\Tasks\TaskAccess;
use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Project\Infrastructure\Services\ProjectRoster;
use App\Modules\Project\Infrastructure\Services\WorkspaceRoster;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Exceptions\BusinessException;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * What the project.* scope of the caller allows on the project, or the workspace, a request names. The route has already
 * checked that the caller holds the permission; here it is a question of which projects, and of the role.
 *
 * - TENANT: every project of the tenant, whatever the caller's role (or none).
 * - PARTICIPANT: the projects the caller reaches (ProjectMembership). Looking needs no more; changing a project or its
 *   people needs MANAGER in the project or OWNER of its workspace. Creating one needs OWNER or MEMBER of the workspace.
 *
 * Refusals are the same 403 the permission middleware gives.
 */
final class ProjectAccess
{
    private const CREATING_ROLES = [WorkspaceMember::OWNER, 'MEMBER'];

    public function __construct(
        private readonly DataScopeFilter $scope,
        private readonly ProjectRoster $projects,
        private readonly WorkspaceRoster $workspaces,
        private readonly TaskAccess $tasks,
    ) {}

    /**
     * May the caller make a project in this workspace? The workspace must be there (422 otherwise); with PARTICIPANT the
     * caller must be an active OWNER or MEMBER of it (a VIEWER, or someone outside it, gets 403).
     */
    public function forCreate(Request $request, string $workspaceId): Workspace
    {
        $workspace = Workspace::query()->find($workspaceId)
            ?? throw new BusinessException('workspace_not_found', 'The project workspace does not exist.', 422);

        $this->require($this->mayCreateIn($request, $workspace, fn () => $this->workspaces->activeRoleOf($workspace->id, $this->callerId($request))));

        return $workspace;
    }

    /** @param  Closure(): (string|null)  $role  the caller's active role in the workspace, asked only when it decides */
    public function mayCreateIn(Request $request, Workspace $workspace, Closure $role): bool
    {
        return $this->scope->coversTenant($request, 'project.create')
            || ($this->scope->covers($request, 'project.create', $workspace) && in_array($role(), self::CREATING_ROLES, true));
    }

    /** May the caller look at this project (project.view)? */
    public function forView(Request $request, Project $project): void
    {
        $this->require($this->scope->covers($request, 'project.view', $project));
    }

    /**
     * May the caller use a changing permission (update, delete, manage_members) on this project? With PARTICIPANT only a
     * MANAGER of the project or an OWNER of its workspace may.
     */
    public function forChange(Request $request, string $permission, Project $project): void
    {
        $caller = $this->callerId($request);
        $this->require($this->mayChange($request, $permission, $project, fn () => $this->projects->activeRoleOf($project->id, $caller) === ProjectMember::MANAGER
            || $this->workspaces->activeRoleOf($project->workspace_id, $caller) === WorkspaceMember::OWNER));
    }

    /**
     * Puts on each project what the caller may do with it (Project::$abilities), by the very rules of forChange, and as
     * its status allows: an archived project is only restored or deleted, and only an archived one is restored. `update`
     * stands for everything that asks project.update on a live project: its fields, status, archiving, board, labels and
     * sprints. `create_task` is the rule of TaskAccess. The roles of the caller are read once for all the projects.
     *
     * @param  array<array-key, Project>  $projects
     */
    public function tell(Request $request, array $projects): void
    {
        $caller = $this->callerId($request);
        $inProject = $this->projects->activeRolesOf(array_values(array_map(fn (Project $project) => $project->id, $projects)), $caller);
        $inWorkspace = $this->workspaces->activeRolesOf(array_values(array_unique(array_map(fn (Project $project) => $project->workspace_id, $projects))), $caller);

        foreach ($projects as $project) {
            $leads = fn (): bool => ($inProject[$project->id] ?? null) === ProjectMember::MANAGER
                || ($inWorkspace[$project->workspace_id] ?? null) === WorkspaceMember::OWNER;
            $works = fn (): bool => TaskAccess::works($inProject[$project->id] ?? null, $inWorkspace[$project->workspace_id] ?? null);
            $archived = $project->status === ProjectStatus::ARCHIVED;
            $update = $this->mayChange($request, 'project.update', $project, $leads);
            $project->abilities = [
                'update' => $update && ! $archived,
                'restore' => $update && $archived,
                'manage_members' => ! $archived && $this->mayChange($request, 'project.manage_members', $project, $leads),
                'delete' => $this->mayChange($request, 'project.delete', $project, $leads),
                'create_task' => ! $archived && $this->tasks->mayCreateIn($request, $project, $works),
            ];
        }
    }

    /** @param  Closure(): bool  $leads  is the caller a MANAGER of the project or an OWNER of its workspace, asked only when it decides */
    private function mayChange(Request $request, string $permission, Project $project, Closure $leads): bool
    {
        return $this->scope->coversTenant($request, $permission)
            || ($this->scope->covers($request, $permission, $project) && $leads());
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
