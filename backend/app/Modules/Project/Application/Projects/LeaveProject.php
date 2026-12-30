<?php

namespace App\Modules\Project\Application\Projects;

use App\Modules\Project\Events\TasksChanged;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Services\ProjectJournal;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\RealtimeAccess;

/**
 * Takes a person out of a project, and off its live tasks whatever their status. One audit entry for the project and one
 * per task, saying why.
 *
 * Runs inside the transaction of the use case that takes the person out, which already holds the project's row lock for
 * update: giving a task to someone takes that lock too (ManageTasks), so nobody is given a task while they leave.
 */
final class LeaveProject
{
    public const LEFT_PROJECT = 'removed_from_project';

    public const LEFT_WORKSPACE = 'removed_from_workspace';

    public function __construct(
        private readonly ProjectJournal $journal,
        private readonly AuditLogger $audit,
        private readonly RealtimeAccess $realtime,
    ) {}

    public function __invoke(string $projectId, string $tenantUserId, string $userId, string $role, string $reason): void
    {
        ProjectMember::query()->where('project_id', $projectId)->where('tenant_user_id', $tenantUserId)->delete();
        $this->realtime->narrowed();

        $theirs = Task::query()->where('project_id', $projectId)->where('assignee_tenant_user_id', $tenantUserId);
        $ids = array_values(array_map(strval(...), $theirs->clone()->orderBy('id')->lockForUpdate()->pluck('id')->all()));
        if ($ids !== []) {
            $theirs->update(['assignee_tenant_user_id' => null]);
        }

        $tasks = new TasksChanged('task.updated', $ids, ['assignee_id' => $userId], ['assignee_id' => null, 'reason' => $reason]);
        $this->journal->record('project.member_removed', $projectId, $projectId, ['user_id' => $userId, 'role' => $role],
            $reason === self::LEFT_WORKSPACE ? ['reason' => $reason] : [], tasks: $tasks);
        foreach ($ids as $id) {
            $this->audit->record($tasks->action, 'task', $id, $tasks->old, $tasks->new);
        }
    }
}
