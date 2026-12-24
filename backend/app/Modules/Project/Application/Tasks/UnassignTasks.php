<?php

namespace App\Modules\Project\Application\Tasks;

use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Shared\Contracts\AuditLogger;

/**
 * Takes a person off the live tasks of a project they leave, whatever the status of the tasks. One audit entry per task,
 * saying why.
 *
 * Runs inside the transaction of the use case that takes the person out, which already holds the project's row lock for
 * update: giving a task to someone takes that lock too (ManageTasks), so nobody is given a task while they leave.
 */
final class UnassignTasks
{
    public const LEFT_PROJECT = 'removed_from_project';

    public const LEFT_WORKSPACE = 'removed_from_workspace';

    public function __construct(private readonly AuditLogger $audit) {}

    public function __invoke(string $projectId, string $tenantUserId, string $userId, string $reason): void
    {
        $ids = Task::query()
            ->where('project_id', $projectId)
            ->where('assignee_tenant_user_id', $tenantUserId)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }

        Task::query()
            ->where('project_id', $projectId)
            ->where('assignee_tenant_user_id', $tenantUserId)
            ->update(['assignee_tenant_user_id' => null]);

        foreach ($ids as $id) {
            $this->audit->record('task.updated', 'task', (string) $id, ['assignee_id' => $userId], ['assignee_id' => null, 'reason' => $reason]);
        }
    }
}
