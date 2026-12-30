<?php

namespace App\Modules\Project\Application\Workspaces;

use App\Modules\Project\Application\Projects\ProjectAccess;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Project\Infrastructure\Services\WorkspaceRoster;
use App\Shared\Contracts\DataScopeFilter;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * What the project_workspace.* scope of the caller allows on the workspace a request names. The route has already checked
 * that the caller holds the permission; here it is only a question of which workspaces, and of the role in them.
 *
 * - TENANT: every workspace of the tenant, whatever the caller's role in it (or none).
 * - PARTICIPANT: the workspaces the caller is an active member of; looking needs any role, changing the workspace or
 *   its members needs OWNER.
 *
 * Refusals are the same 403 the permission middleware gives.
 */
final class WorkspaceAccess
{
    public function __construct(
        private readonly DataScopeFilter $scope,
        private readonly WorkspaceRoster $roster,
        private readonly ProjectAccess $projects,
    ) {}

    /** May the caller look at this workspace and who is in it (project_workspace.view)? */
    public function forView(Request $request, Workspace $workspace): void
    {
        $this->require($this->scope->covers($request, 'project_workspace.view', $workspace));
    }

    /**
     * May the caller use a changing permission (update, delete, manage_members) on this workspace? With PARTICIPANT
     * scope only an OWNER of the workspace may.
     */
    public function forChange(Request $request, string $permission, Workspace $workspace): void
    {
        $this->require($this->mayChange($request, $permission, $workspace, fn () => $this->roster->activeRoleOf($workspace->id, $this->callerId($request))));
    }

    /**
     * Puts on each workspace what the caller may do with it (Workspace::$abilities), by the very rules the endpoints ask:
     * update, delete, manage_members (forChange) and create_project (ProjectAccess::forCreate). The roles of the caller are
     * read once for all of them. It says who may, not that it will work: a workspace that holds projects is not deleted.
     *
     * @param  array<array-key, Workspace>  $workspaces
     */
    public function tell(Request $request, array $workspaces): void
    {
        $roles = $this->roster->activeRolesOf(array_values(array_map(fn (Workspace $workspace) => $workspace->id, $workspaces)), $this->callerId($request));

        foreach ($workspaces as $workspace) {
            $role = fn (): ?string => $roles[$workspace->id] ?? null;
            $workspace->abilities = [
                'update' => $this->mayChange($request, 'project_workspace.update', $workspace, $role),
                'delete' => $this->mayChange($request, 'project_workspace.delete', $workspace, $role),
                'manage_members' => $this->mayChange($request, 'project_workspace.manage_members', $workspace, $role),
                'create_project' => $this->projects->mayCreateIn($request, $workspace, $role),
            ];
        }
    }

    /** @param  Closure(): (string|null)  $role  the caller's active role in the workspace, asked only when it decides */
    private function mayChange(Request $request, string $permission, Workspace $workspace, Closure $role): bool
    {
        return $this->scope->coversTenant($request, $permission)
            || ($this->scope->covers($request, $permission, $workspace) && $role() === WorkspaceMember::OWNER);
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
