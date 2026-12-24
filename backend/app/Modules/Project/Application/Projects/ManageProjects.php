<?php

namespace App\Modules\Project\Application\Projects;

use App\Modules\Project\Application\Tasks\UnassignTasks;
use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Services\ProjectBoard;
use App\Modules\Project\Infrastructure\Services\ProjectRoster;
use App\Modules\Project\Infrastructure\Services\WorkspaceRoster;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Projects of the current tenant. Runs inside the tenant context; the route checks the project.* permission,
 * ProjectAccess the scope and the role.
 *
 * - A project is made in one workspace and stays there; its code is unique in the tenant among live projects and never
 *   changes (it is the prefix of task keys).
 * - Making one takes the row lock of its workspace, the lock a workspace being deleted takes, so a project is never made
 *   in a workspace that is going away. The creator becomes its MANAGER when they are an active member of the workspace;
 *   someone who reaches the workspace by the TENANT scope alone is not put in (a project member is a workspace member).
 *   The board starts with one column for each status of a task (ProjectColumn::DEFAULTS).
 * - Every change of a project takes its row lock first and reads it again, so two changes run one after the other.
 * - The status moves as ProjectStatus says. Archiving keeps the status it leaves in status_before_archive, restoring goes
 *   back to it; an archived project cannot be changed, moved or archived again (409 project_archived), only restored or
 *   deleted.
 * - Deleting is soft; the code is free again afterwards, and the members stay (they count for nothing, ProjectMembership).
 * - Only an active member of the project's workspace can be put in the project; the people of an archived project do
 *   not change (409 project_archived), except that leaving the workspace takes a person out of all its projects
 *   (ManageWorkspaces). No last manager is kept. Use cases that touch both lock the workspace first, then the project.
 */
final class ManageProjects
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly WorkspaceRoster $workspaces,
        private readonly ProjectRoster $roster,
        private readonly UnassignTasks $unassign,
        private readonly ProjectBoard $board,
    ) {}

    public function create(Workspace $workspace, string $code, string $name, ?string $description, string $creatorId): Project
    {
        return DB::transaction(function () use ($workspace, $code, $name, $description, $creatorId): Project {
            // Read again under the lock: the workspace may have been deleted while this request waited for it.
            $workspace = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->first()
                ?? throw new BusinessException('workspace_not_found', 'The project workspace does not exist.', 422);

            if ($this->codeTaken($code)) {
                throw self::codeTakenError($code);
            }

            $project = new Project(['workspace_id' => $workspace->id, 'code' => $code, 'name' => $name, 'description' => $description]);
            $project->created_by = $creatorId;
            try {
                $project->save();
            } catch (QueryException $e) {
                // The unique index on live codes, should a writer outside this use case have raced us.
                throw $e->getCode() === '23505' ? self::codeTakenError($code) : $e;
            }

            $this->board->addDefaultColumns($project->id);

            $manager = null;
            $member = $this->workspaces->member($workspace->id, $creatorId);
            if ($member !== null && $member->status === 'ACTIVE') {
                ProjectMember::query()->create(['project_id' => $project->id, 'tenant_user_id' => $member->tenant_user_id, 'role' => ProjectMember::MANAGER]);
                $manager = $creatorId;
            }

            $this->audit->record('project.created', 'project', $project->id, newValues: [
                'workspace_id' => $workspace->id, 'code' => $code, 'name' => $name, 'description' => $description, 'manager_user_id' => $manager,
            ]);

            return $project->refresh();
        });
    }

    /**
     * Changes the fields given (name, description); the others stay. Nothing different, nothing written.
     *
     * @param  array{name?: string, description?: string|null}  $changes
     */
    public function update(Project $project, array $changes): Project
    {
        return DB::transaction(function () use ($project, $changes): Project {
            $project = $this->lockUnarchived($project);

            $old = [];
            $new = [];
            foreach ($changes as $field => $value) {
                if ($project->getAttribute($field) !== $value) {
                    $old[$field] = $project->getAttribute($field);
                    $new[$field] = $value;
                }
            }
            if ($new === []) {
                return $project;
            }

            $project->update($new);
            $this->audit->record('project.updated', 'project', $project->id, $old, $new);

            return $project;
        });
    }

    public function changeStatus(Project $project, string $status): Project
    {
        return DB::transaction(function () use ($project, $status): Project {
            $project = $this->lockUnarchived($project);

            $from = $project->status;
            if (! ProjectStatus::canMove($from, $status)) {
                throw new BusinessException('project_status_invalid', "A project cannot go from [{$from}] to [{$status}].", 409, [
                    'from' => $from, 'to' => $status, 'allowed' => ProjectStatus::MOVES[$from] ?? [],
                ]);
            }

            $project->forceFill(['status' => $status])->save();
            $this->audit->record('project.status_changed', 'project', $project->id, ['status' => $from], ['status' => $status]);

            return $project;
        });
    }

    public function archive(Project $project): Project
    {
        return DB::transaction(function () use ($project): Project {
            $project = $this->lockUnarchived($project);

            $from = $project->status;
            $project->forceFill(['status' => ProjectStatus::ARCHIVED, 'status_before_archive' => $from])->save();
            $this->audit->record('project.archived', 'project', $project->id, ['status' => $from], ['status' => ProjectStatus::ARCHIVED]);

            return $project;
        });
    }

    public function restore(Project $project): Project
    {
        return DB::transaction(function () use ($project): Project {
            $project = $this->lock($project);
            if ($project->status !== ProjectStatus::ARCHIVED) {
                throw new BusinessException('project_not_archived', 'This project is not archived.', 409);
            }

            $to = (string) $project->status_before_archive;
            $project->forceFill(['status' => $to, 'status_before_archive' => null])->save();
            $this->audit->record('project.restored', 'project', $project->id, ['status' => ProjectStatus::ARCHIVED], ['status' => $to]);

            return $project;
        });
    }

    /** Soft-deletes the project, archived or not. Its code is free again afterwards. */
    public function delete(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $project = $this->lock($project);

            $project->delete();
            $this->audit->record('project.deleted', 'project', $project->id, [
                'workspace_id' => $project->workspace_id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status,
            ]);
        });
    }

    /**
     * Puts an active member of the project's workspace in the project. The workspace is locked first, then the project
     * (the order every use case that touches both keeps), so nobody leaves the workspace in between.
     */
    public function addMember(Project $project, string $userId, string $role): ProjectMember
    {
        return DB::transaction(function () use ($project, $userId, $role): ProjectMember {
            $project = $this->lockWithWorkspace($project);

            $inWorkspace = $this->workspaces->member($project->workspace_id, $userId);
            if ($inWorkspace === null || $inWorkspace->status !== 'ACTIVE') {
                throw new BusinessException('project_member_not_in_workspace', "The person is not an active member of the project's workspace.", 422);
            }
            if ($this->roster->has($project->id, $inWorkspace->tenant_user_id)) {
                throw new BusinessException('project_member_exists', 'This person is already in the project.', 409);
            }

            ProjectMember::query()->create(['project_id' => $project->id, 'tenant_user_id' => $inWorkspace->tenant_user_id, 'role' => $role]);
            $this->audit->record('project.member_added', 'project', $project->id, newValues: ['user_id' => $userId, 'role' => $role]);

            // Read back for created_at, which the database sets, and the status of the membership.
            return $this->roster->member($project->id, $userId) ?? throw new ModelNotFoundException;
        });
    }

    public function changeMemberRole(Project $project, string $userId, string $role): ProjectMember
    {
        return DB::transaction(function () use ($project, $userId, $role): ProjectMember {
            $project = $this->lockWithWorkspace($project);
            $member = $this->memberOrFail($project, $userId);

            if ($member->role === $role) {
                return $member;
            }

            $old = $member->role;
            // Only the role is written: user_id and status came along from tenant_users and are no columns here.
            ProjectMember::query()->where('project_id', $project->id)->where('tenant_user_id', $member->tenant_user_id)->update(['role' => $role]);
            $member->role = $role;

            $this->audit->record('project.member_role_changed', 'project', $project->id, ['user_id' => $userId, 'role' => $old], ['user_id' => $userId, 'role' => $role]);

            return $member;
        });
    }

    /**
     * Takes a person out of the project, and off the tasks of it they were given. No last manager is kept: an owner of the
     * workspace can always step in.
     */
    public function removeMember(Project $project, string $userId): void
    {
        DB::transaction(function () use ($project, $userId): void {
            $project = $this->lockWithWorkspace($project);
            $member = $this->memberOrFail($project, $userId);

            ProjectMember::query()->where('project_id', $project->id)->where('tenant_user_id', $member->tenant_user_id)->delete();
            $this->audit->record('project.member_removed', 'project', $project->id, ['user_id' => $userId, 'role' => $member->role]);
            ($this->unassign)($project->id, $member->tenant_user_id, $userId, UnassignTasks::LEFT_PROJECT);
        });
    }

    /** The workspace of the project locked, then the project locked and read again; an archived project is read-only. */
    private function lockWithWorkspace(Project $project): Project
    {
        Workspace::query()->whereKey($project->workspace_id)->lockForUpdate()->firstOrFail();

        return $this->lockUnarchived($project);
    }

    private function memberOrFail(Project $project, string $userId): ProjectMember
    {
        return $this->roster->member($project->id, $userId)
            ?? throw (new ModelNotFoundException)->setModel(ProjectMember::class);
    }

    /** The project read again with its row locked; gone (deleted meanwhile) is a 404 like any other. */
    private function lock(Project $project): Project
    {
        return Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
    }

    private function lockUnarchived(Project $project): Project
    {
        $project = $this->lock($project);
        if ($project->status === ProjectStatus::ARCHIVED) {
            throw new BusinessException('project_archived', 'This project is archived. Restore it first.', 409);
        }

        return $project;
    }

    private function codeTaken(string $code): bool
    {
        return Project::query()->whereRaw('lower(code) = lower(?)', [$code])->exists();
    }

    private static function codeTakenError(string $code): BusinessException
    {
        return new BusinessException('project_code_taken', "Another project is already called [{$code}].", 409);
    }
}
