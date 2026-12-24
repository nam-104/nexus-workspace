<?php

namespace App\Modules\Project\Application\Workspaces;

use App\Modules\Project\Application\Tasks\UnassignTasks;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Project\Infrastructure\Services\WorkspaceRoster;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Project workspaces of the current tenant and who is in them. Runs inside the tenant context; the route checks the
 * project_workspace.* permission, WorkspaceAccess the scope and the role in the workspace.
 *
 * - The person who makes a workspace is its first OWNER.
 * - Only an ACTIVE member of the tenant can be put in a workspace. One who is suspended later keeps the row, holds nothing
 *   while suspended (WorkspaceMembership) and can still be taken out.
 * - A workspace keeps at least one OWNER whose tenant membership is ACTIVE: the last one cannot be taken out or given
 *   another role. Owners who are suspended do not count, so they never stand in for a real one.
 * - Every change takes the row lock of the workspace first, so two changes to the owners of one workspace run one after
 *   the other and cannot both take out "another" owner, and a workspace being deleted gains no member meanwhile.
 * - Deleting is soft and keeps the members: a deleted workspace counts for nobody (WorkspaceMembership). A workspace
 *   that still holds a project, archived or not, is not deleted (409 workspace_has_projects).
 * - Someone taken out of a workspace is taken out of every project of it as well (a project member is a workspace
 *   member), and off the tasks they were given there.
 */
final class ManageWorkspaces
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly WorkspaceRoster $roster,
        private readonly UnassignTasks $unassign,
    ) {}

    public function create(string $code, string $name, ?string $description, string $creatorId): Workspace
    {
        return DB::transaction(function () use ($code, $name, $description, $creatorId): Workspace {
            // The tenant middleware let the caller in, so this is there; a membership suspended since is no owner.
            $tenantUserId = $this->roster->activeTenantUserId($creatorId) ?? throw new AuthorizationException;

            if ($this->codeTaken($code)) {
                throw self::codeTakenError($code);
            }

            $workspace = new Workspace(['code' => $code, 'name' => $name, 'description' => $description]);
            $workspace->created_by = $creatorId;
            try {
                $workspace->save();
            } catch (QueryException $e) {
                // The unique index on live codes, should a writer outside this use case have raced us.
                throw $e->getCode() === '23505' ? self::codeTakenError($code) : $e;
            }

            WorkspaceMember::query()->create(['workspace_id' => $workspace->id, 'tenant_user_id' => $tenantUserId, 'role' => WorkspaceMember::OWNER]);

            $this->audit->record('project_workspace.created', 'project_workspace', $workspace->id, newValues: [
                'code' => $code, 'name' => $name, 'description' => $description, 'owner_user_id' => $creatorId,
            ]);

            return $workspace->refresh();
        });
    }

    /**
     * Changes the fields given (code, name, description); the others stay. Nothing different, nothing written.
     *
     * @param  array{code?: string, name?: string, description?: string|null}  $changes
     */
    public function update(Workspace $workspace, array $changes): Workspace
    {
        return DB::transaction(function () use ($workspace, $changes): Workspace {
            $workspace = $this->lock($workspace);

            $old = [];
            $new = [];
            foreach ($changes as $field => $value) {
                if ($workspace->getAttribute($field) !== $value) {
                    $old[$field] = $workspace->getAttribute($field);
                    $new[$field] = $value;
                }
            }
            if ($new === []) {
                return $workspace;
            }
            if (isset($new['code']) && $this->codeTaken($new['code'], $workspace->id)) {
                throw self::codeTakenError($new['code']);
            }

            try {
                $workspace->update($new);
            } catch (QueryException $e) {
                throw $e->getCode() === '23505' ? self::codeTakenError((string) ($new['code'] ?? '')) : $e;
            }

            $this->audit->record('project_workspace.updated', 'project_workspace', $workspace->id, $old, $new);

            return $workspace;
        });
    }

    /**
     * Soft-deletes the workspace. Its code is free again afterwards; the members stay, and count for nothing.
     */
    public function delete(Workspace $workspace): void
    {
        DB::transaction(function () use ($workspace): void {
            // Under the lock a project being made in this workspace takes too (ManageProjects::create).
            $workspace = $this->lock($workspace);

            if (Project::query()->where('workspace_id', $workspace->id)->exists()) {
                throw new BusinessException('workspace_has_projects', 'Projects are still in this workspace, archived ones too. Delete them first.', 409);
            }

            $workspace->delete();
            $this->audit->record('project_workspace.deleted', 'project_workspace', $workspace->id, ['code' => $workspace->code, 'name' => $workspace->name]);
        });
    }

    public function addMember(Workspace $workspace, string $userId, string $role): WorkspaceMember
    {
        return DB::transaction(function () use ($workspace, $userId, $role): WorkspaceMember {
            $workspace = $this->lock($workspace);

            $tenantUserId = $this->roster->activeTenantUserId($userId)
                ?? throw new BusinessException('workspace_member_not_found', 'The person is not an active member of the organisation.', 422);
            if ($this->roster->has($workspace->id, $tenantUserId)) {
                throw new BusinessException('workspace_member_exists', 'This person is already in the workspace.', 409);
            }

            WorkspaceMember::query()->create(['workspace_id' => $workspace->id, 'tenant_user_id' => $tenantUserId, 'role' => $role]);
            $this->audit->record('project_workspace.member_added', 'project_workspace', $workspace->id, newValues: ['user_id' => $userId, 'role' => $role]);

            // Read back for created_at, which the database sets, and the status of the membership.
            return $this->roster->member($workspace->id, $userId) ?? throw new ModelNotFoundException;
        });
    }

    public function changeRole(Workspace $workspace, string $userId, string $role): WorkspaceMember
    {
        return DB::transaction(function () use ($workspace, $userId, $role): WorkspaceMember {
            $workspace = $this->lock($workspace);
            $member = $this->memberOrFail($workspace, $userId);

            if ($member->role === $role) {
                return $member;
            }
            if ($member->role === WorkspaceMember::OWNER) {
                $this->keepAnOwner($workspace, $member);
            }

            $old = $member->role;
            // Only the role is written: user_id and status came along from tenant_users and are no columns here.
            WorkspaceMember::query()
                ->where('workspace_id', $workspace->id)
                ->where('tenant_user_id', $member->tenant_user_id)
                ->update(['role' => $role]);
            $member->role = $role;

            $this->audit->record('project_workspace.member_role_changed', 'project_workspace', $workspace->id, ['user_id' => $userId, 'role' => $old], ['user_id' => $userId, 'role' => $role]);

            return $member;
        });
    }

    public function removeMember(Workspace $workspace, string $userId): void
    {
        DB::transaction(function () use ($workspace, $userId): void {
            $workspace = $this->lock($workspace);
            $member = $this->memberOrFail($workspace, $userId);

            if ($member->role === WorkspaceMember::OWNER) {
                $this->keepAnOwner($workspace, $member);
            }

            WorkspaceMember::query()
                ->where('workspace_id', $workspace->id)
                ->where('tenant_user_id', $member->tenant_user_id)
                ->delete();
            $this->audit->record('project_workspace.member_removed', 'project_workspace', $workspace->id, ['user_id' => $userId, 'role' => $member->role]);

            $this->removeFromProjects($workspace, $member->tenant_user_id, $userId);
        });
    }

    /**
     * Someone who leaves a workspace leaves every project of it too, archived and soft-deleted ones included: a member of
     * a project is a member of its workspace. One audit entry per project, saying why, and one per task they are taken off.
     * Runs under the workspace lock that the project member use cases take first as well; the projects are locked next, in
     * the order of their ids, as giving someone a task locks only the project.
     */
    private function removeFromProjects(Workspace $workspace, string $tenantUserId, string $userId): void
    {
        $projects = Project::withTrashed()
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', ProjectMember::query()->where('tenant_user_id', $tenantUserId)->select('project_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
        $rows = ProjectMember::query()
            ->where('tenant_user_id', $tenantUserId)
            ->whereIn('project_id', $projects)
            ->orderBy('project_id')
            ->get(['project_id', 'role']);

        foreach ($rows as $row) {
            ProjectMember::query()->where('project_id', $row->project_id)->where('tenant_user_id', $tenantUserId)->delete();
            $this->audit->record('project.member_removed', 'project', $row->project_id, ['user_id' => $userId, 'role' => $row->role], ['reason' => UnassignTasks::LEFT_WORKSPACE]);
            ($this->unassign)($row->project_id, $tenantUserId, $userId, UnassignTasks::LEFT_WORKSPACE);
        }
    }

    /**
     * Refuses to take away the last OWNER whose tenant membership is ACTIVE. An owner who is suspended was never counted,
     * so taking them away changes nothing and is allowed.
     */
    private function keepAnOwner(Workspace $workspace, WorkspaceMember $owner): void
    {
        if ($owner->status === 'ACTIVE' && $this->roster->activeOwnerCount($workspace->id) <= 1) {
            throw new BusinessException('workspace_last_owner', 'A workspace keeps at least one active owner. Make someone else owner first.', 409);
        }
    }

    private function memberOrFail(Workspace $workspace, string $userId): WorkspaceMember
    {
        return $this->roster->member($workspace->id, $userId)
            ?? throw (new ModelNotFoundException)->setModel(WorkspaceMember::class);
    }

    /** The workspace read again with its row locked; gone (deleted meanwhile) is a 404 like any other. */
    private function lock(Workspace $workspace): Workspace
    {
        return Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
    }

    private function codeTaken(string $code, ?string $exceptId = null): bool
    {
        return Workspace::query()
            ->whereRaw('lower(code) = lower(?)', [$code])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    private static function codeTakenError(string $code): BusinessException
    {
        return new BusinessException('workspace_code_taken', "Another workspace is already called [{$code}].", 409);
    }
}
