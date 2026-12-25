<?php

namespace App\Modules\Project\Application\Tasks;

use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectLabel;
use App\Modules\Project\Infrastructure\Persistence\Models\Sprint;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Persistence\Models\TaskLabel;
use App\Modules\Project\Infrastructure\Services\ProjectBoard;
use App\Modules\Project\Infrastructure\Services\ProjectJournal;
use App\Modules\Project\Infrastructure\Services\ProjectRoster;
use App\Modules\Project\Infrastructure\Services\SprintLog;
use App\Modules\Project\Infrastructure\Services\TaskReader;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Tasks of the current tenant. Runs inside the tenant context; the route checks the task.* permission, TaskAccess the
 * scope and the role.
 *
 * - Locks go project first, then task (after workspaces, the order of the whole module). Making a task takes the
 *   project's row lock for update: it hands out the next number (projects.next_task_number) and checks that the project
 *   is live and not archived. So does moving one to another status, as both give the task a place on the board
 *   (ProjectBoard). Changing or deleting one takes the project's row lock for share, which archiving, deleting the
 *   project and changing its people (all for update) wait for, while other tasks of the project change alongside; then
 *   the task's own row lock, reading it again.
 * - The tasks of an archived project are read-only (409 project_archived); those of a deleted project are gone (404).
 * - The assignee is named by user id and kept as the tenant membership; it must be an ACTIVE MANAGER or MEMBER of the
 *   project (422 task_assignee_invalid otherwise), checked under the project's lock, so nobody leaves meanwhile.
 * - A subtask is made under a live task of the same project that is no subtask itself (422 task_parent_invalid
 *   otherwise), checked under the project's lock, which deleting the parent waits for. The parent never changes later, so
 *   there is one level and no cycle.
 * - The labels are given as a whole set, all of the task's project (422 task_label_invalid otherwise); deleting a label
 *   takes the project's lock for update, so none goes away meanwhile.
 * - The sprint is one of the task's project (422 task_sprint_invalid otherwise) that is not completed (409
 *   sprint_completed), or none: the backlog. Checked under the project's lock, which starting, completing and deleting a
 *   sprint wait for. A task may leave a completed sprint. A subtask has a sprint of its own, whatever its parent's.
 *   What changes the numbers of a running sprint goes to SprintLog.
 * - The status moves freely between the five; the same status writes nothing. The card goes to the end of the first
 *   column of the new status, and a new task to the end of the first TODO column. Deleting is soft, and refused while the
 *   task still has live subtasks (409 task_has_subtasks).
 *
 * Every change writes one audit entry with what changed; nothing different, nothing written.
 */
final class ManageTasks
{
    public function __construct(
        private readonly ProjectJournal $journal,
        private readonly ProjectRoster $roster,
        private readonly TaskReader $reader,
        private readonly ProjectBoard $board,
        private readonly SprintLog $sprints,
    ) {}

    /**
     * @param  array{title: string, description?: string|null, priority?: string, due_date?: string|null}  $fields
     * @param  list<string>  $labelIds
     */
    public function create(Project $project, array $fields, ?string $assigneeUserId, string $creatorId, ?string $parentId = null, array $labelIds = [], ?string $sprintId = null): Task
    {
        $id = DB::transaction(function () use ($project, $fields, $assigneeUserId, $creatorId, $parentId, $labelIds, $sprintId): string {
            // Read again under the lock: the project may have been deleted or archived while this request waited.
            $project = Project::query()->whereKey($project->id)->lockForUpdate()->first()
                ?? throw new BusinessException('project_not_found', 'The project does not exist.', 422);
            self::refuseArchived($project);
            $assignee = $this->assigneeMembership($project, $assigneeUserId);
            $this->requireParent($project, $parentId);
            $labels = $this->labels($project, $labelIds);
            $sprint = $this->sprint($project, $sprintId);

            $number = $project->next_task_number;
            // On the base query: taking a number is no change of the project, so its updated_at stays.
            Project::query()->whereKey($project->id)->toBase()->increment('next_task_number');

            $task = new Task(['project_id' => $project->id, 'parent_task_id' => $parentId, ...$fields]);
            $task->forceFill([
                'number' => $number,
                'code' => "{$project->code}-{$number}",
                'status' => 'TODO',
                ...$this->board->endOf($project->id, 'TODO'),
                'priority' => $fields['priority'] ?? 'MEDIUM',
                'assignee_tenant_user_id' => $assignee,
                'sprint_id' => $sprint?->id,
                'created_by' => $creatorId,
            ])->save();
            $this->writeLabels($task, [], $labels->modelKeys());
            $this->sprints->change($task, null, SprintLog::stateOf($task));

            $this->journal->record('task.created', $task->project_id, $task->id, new: [
                'project_id' => $project->id, 'code' => $task->code, 'title' => $task->title, 'description' => $task->description,
                'priority' => $task->priority, 'due_date' => $fields['due_date'] ?? null, 'assignee_id' => $assigneeUserId,
                'parent_task_id' => $parentId, 'sprint_id' => $sprint?->id, 'sprint' => $sprint?->name, 'labels' => self::names($labels),
            ]);

            return $task->id;
        });

        return $this->read($id);
    }

    /**
     * Changes the fields given (title, description, priority, due_date, assignee_id, sprint_id, label_ids); the others stay.
     * The audit entry names the labels and the sprints, as both can be deleted later.
     *
     * @param  array{title?: string, description?: string|null, priority?: string, due_date?: string|null, assignee_id?: string|null, sprint_id?: string|null, label_ids?: list<string>}  $changes
     */
    public function update(Task $task, array $changes): Task
    {
        DB::transaction(function () use ($task, $changes): void {
            [$project, $task] = $this->lock($task);
            $current = $this->read($task->id);

            $old = [];
            $new = [];
            // Ids as the database gives them back, so that the same one typed in capitals is no change.
            foreach (['assignee_id', 'sprint_id'] as $field) {
                if (isset($changes[$field])) {
                    $changes[$field] = strtolower($changes[$field]);
                }
            }
            foreach (['title', 'description', 'priority', 'due_date', 'assignee_id', 'sprint_id'] as $field) {
                if (! array_key_exists($field, $changes)) {
                    continue;
                }
                $before = $field === 'due_date' ? $current->due_date?->toDateString() : $current->getAttribute($field);
                if ($before !== $changes[$field]) {
                    $old[$field] = $before;
                    $new[$field] = $changes[$field];
                }
            }
            $labels = array_key_exists('label_ids', $changes) ? $this->labels($project, $changes['label_ids']) : $current->labels;
            $relabel = $labels->diff($current->labels)->isNotEmpty() || $current->labels->diff($labels)->isNotEmpty();
            if ($relabel) {
                $old['labels'] = self::names($current->labels);
                $new['labels'] = self::names($labels);
            }
            if ($new === []) {
                return;
            }

            if (array_key_exists('sprint_id', $new)) {
                $old['sprint'] = $current->sprint_id === null ? null : Sprint::query()->whereKey($current->sprint_id)->value('name');
                $new['sprint'] = $this->sprint($project, $new['sprint_id'])?->name;
            }

            $write = array_diff_key($new, ['assignee_id' => true, 'sprint' => true, 'labels' => true]);
            if (array_key_exists('assignee_id', $new)) {
                $write['assignee_tenant_user_id'] = $this->assigneeMembership($project, $new['assignee_id']);
            }
            if ($relabel) {
                $this->writeLabels($task, $current->labels->modelKeys(), $labels->modelKeys());
            }
            $was = SprintLog::stateOf($task);
            // Other labels change the task too: updated_at moves although no column of the task does.
            $write === [] ? $task->touch() : $task->forceFill($write)->save();
            $this->sprints->change($task, $was, SprintLog::stateOf($task));
            $this->journal->record('task.updated', $task->project_id, $task->id, $old, $new);
        });

        return $this->read($task->id);
    }

    public function changeStatus(Task $task, string $status): Task
    {
        DB::transaction(function () use ($task, $status): void {
            [$project, $task] = $this->lock($task, placing: true);

            $from = $task->status;
            if ($from === $status) {
                return;
            }
            $was = SprintLog::stateOf($task);
            $task->forceFill([
                'status' => $status, ...$this->board->endOf($project->id, $status), 'board_version' => $task->board_version + 1,
            ])->save();
            $this->sprints->change($task, $was, SprintLog::stateOf($task));
            $this->journal->record('task.status_changed', $task->project_id, $task->id, ['status' => $from], ['status' => $status]);
        });

        return $this->read($task->id);
    }

    /** Soft-deletes the task, unless it still has live subtasks. */
    public function delete(Task $task): void
    {
        DB::transaction(function () use ($task): void {
            [, $task] = $this->lock($task);

            if (Task::query()->where('project_id', $task->project_id)->where('parent_task_id', $task->id)->exists()) {
                throw new BusinessException('task_has_subtasks', 'This task still has subtasks. Delete them first.', 409);
            }

            $task->delete();
            $this->sprints->change($task, SprintLog::stateOf($task), null);
            $this->journal->record('task.deleted', $task->project_id, $task->id, [
                'project_id' => $task->project_id, 'code' => $task->code, 'title' => $task->title, 'status' => $task->status,
            ]);
        });
    }

    /**
     * The project of the task locked for share (live, not archived), or for update when the task gets another place on
     * the board; then the task locked for update and read again. Either gone meanwhile is a 404 like any other.
     *
     * @return array{Project, Task}
     */
    private function lock(Task $task, bool $placing = false): array
    {
        $project = Project::query()->whereKey($task->project_id)->lock($placing)->first()
            ?? throw (new ModelNotFoundException)->setModel(Task::class);
        self::refuseArchived($project);

        return [$project, Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail()];
    }

    /** The membership to give the task to (null: nobody), when the user may be given tasks of the project. */
    private function assigneeMembership(Project $project, ?string $userId): ?string
    {
        if ($userId === null) {
            return null;
        }

        return $this->roster->assignableMembershipId($project->id, $userId)
            ?? throw new BusinessException('task_assignee_invalid', 'Tasks can only be given to an active manager or member of the project.', 422);
    }

    /** A live task of the project that is no subtask itself, or none named. */
    private function requireParent(Project $project, ?string $parentId): void
    {
        if ($parentId !== null && ! Task::query()->where('project_id', $project->id)->whereNull('parent_task_id')->whereKey($parentId)->exists()) {
            throw self::parentInvalid();
        }
    }

    /** The one answer to a parent that cannot be: missing, elsewhere, a subtask itself or out of the caller's sight. */
    public static function parentInvalid(): BusinessException
    {
        return new BusinessException('task_parent_invalid', 'A subtask needs a parent task of the same project that is not a subtask itself.', 422);
    }

    /** The sprint of the project to put a task in (null: the backlog). */
    private function sprint(Project $project, ?string $id): ?Sprint
    {
        if ($id === null) {
            return null;
        }
        $sprint = Sprint::query()->where('project_id', $project->id)->whereKey($id)->first()
            ?? throw new BusinessException('task_sprint_invalid', 'A task can only be in a sprint of its own project.', 422);
        if ($sprint->status === Sprint::COMPLETED) {
            throw new BusinessException('sprint_completed', 'This sprint is completed and takes no more tasks.', 409);
        }

        return $sprint;
    }

    /**
     * The labels named, all of the project.
     *
     * @param  list<string>  $ids  without repeats
     * @return Collection<int, ProjectLabel>
     */
    private function labels(Project $project, array $ids): Collection
    {
        $labels = $ids === [] ? new Collection : ProjectLabel::query()->where('project_id', $project->id)->whereKey($ids)->get();
        if ($labels->count() !== count($ids)) {
            throw new BusinessException('task_label_invalid', 'A task only takes labels of its own project.', 422);
        }

        return $labels;
    }

    /**
     * @param  array<int, mixed>  $from  the label ids the task has
     * @param  array<int, mixed>  $to  the label ids it is to have
     */
    private function writeLabels(Task $task, array $from, array $to): void
    {
        $gone = array_values(array_diff($from, $to));
        if ($gone !== []) {
            TaskLabel::query()->where('task_id', $task->id)->whereIn('label_id', $gone)->delete();
        }
        foreach (array_diff($to, $from) as $labelId) {
            TaskLabel::query()->create(['project_id' => $task->project_id, 'task_id' => $task->id, 'label_id' => $labelId]);
        }
    }

    /**
     * @param  Collection<int, ProjectLabel>  $labels
     * @return list<string>
     */
    private static function names(Collection $labels): array
    {
        return array_values($labels->map(fn (ProjectLabel $label): string => $label->name)->sort()->all());
    }

    /** The task as the API shows it, read back after a write (the database sets times, the reader the assignee). */
    private function read(string $id): Task
    {
        return $this->reader->find($id) ?? throw (new ModelNotFoundException)->setModel(Task::class);
    }

    private static function refuseArchived(Project $project): void
    {
        if ($project->status === ProjectStatus::ARCHIVED) {
            throw new BusinessException('project_archived', 'This project is archived. Restore it first.', 409);
        }
    }
}
