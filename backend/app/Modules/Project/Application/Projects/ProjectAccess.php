<?php

namespace App\Modules\Project\Application\Projects;

use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Project\Infrastructure\Services\ProjectRoster;
use App\Modules\Project\Infrastructure\Services\WorkspaceRoster;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Exceptions\BusinessException;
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
    ) {}

    /**
     * May the caller make a project in this workspace? The workspace must be there (422 otherwise); with PARTICIPANT the
     * caller must be an active OWNER or MEMBER of it (a VIEWER, or someone outside it, gets 403).
     */
    public function forCreate(Request $request, string $workspaceId): Workspace
    {
        $workspace = Workspace::query()->find($workspaceId)
            ?? throw new BusinessException('workspace_not_found', 'The project workspace does not exist.', 422);

        if ($this->scope->coversTenant($request, 'project.create')) {
            return $workspace;
        }
        $this->require($this->scope->covers($request, 'project.create', $workspace)
            && in_array($this->workspaces->activeRoleOf($workspace->id, $this->callerId($request)), self::CREATING_ROLES, true));

        return $workspace;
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
        $this->require($this->scope->covers($request, $permission, $project));

        if ($this->scope->coversTenant($request, $permission)) {
            return;
        }
        $caller = $this->callerId($request);
        $this->require($this->projects->activeRoleOf($project->id, $caller) === ProjectMember::MANAGER
            || $this->workspaces->activeRoleOf($project->workspace_id, $caller) === WorkspaceMember::OWNER);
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
