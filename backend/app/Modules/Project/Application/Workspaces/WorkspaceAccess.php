<?php

namespace App\Modules\Project\Application\Workspaces;

use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Project\Infrastructure\Services\WorkspaceRoster;
use App\Shared\Contracts\DataScopeFilter;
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
        $this->require($this->scope->covers($request, $permission, $workspace));

        if ($this->scope->coversTenant($request, $permission)) {
            return;
        }
        $this->require($this->roster->activeRoleOf($workspace->id, (string) $request->user()?->getAuthIdentifier()) === WorkspaceMember::OWNER);
    }

    private function require(bool $allowed): void
    {
        if (! $allowed) {
            throw new AuthorizationException;
        }
    }
}
