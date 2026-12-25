<?php

namespace App\Modules\Work\Application\Activities;

use App\Modules\Project\Events\ProjectActivityRecorded;
use App\Modules\Project\Events\TasksChanged;
use App\Modules\Work\Events\AttachmentActivityRecorded;
use App\Modules\Work\Events\CommentActivityRecorded;
use App\Modules\Work\Infrastructure\Persistence\Models\Activity;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Listens to what is done in projects (comments and files included) and writes it to the activities, in the transaction of the action: an action that
 * is rolled back leaves no activity.
 *
 * The rows are written in a savepoint of their own. When that fails, the action goes on without them and the failure is
 * reported, without the values: they hold what people wrote.
 */
final class RecordActivity
{
    public function ofProject(ProjectActivityRecorded $event): void
    {
        $this->write([
            'project_id' => $event->projectId,
            'task_id' => $event->subjectType === 'task' ? $event->subjectId : null,
            'action' => $event->action,
            'subject_type' => $event->subjectType,
            'subject_id' => $event->subjectId,
        ], $event->actorId, $event->old, $event->new, $event->tasks);
    }

    public function ofComment(CommentActivityRecorded $event): void
    {
        $this->write([
            'project_id' => $event->projectId,
            'task_id' => $event->taskId,
            'action' => $event->action,
            'subject_type' => 'comment',
            'subject_id' => $event->commentId,
        ], $event->actorId, $event->old, $event->new);
    }

    public function ofAttachment(AttachmentActivityRecorded $event): void
    {
        $this->write([
            'project_id' => $event->projectId,
            'task_id' => $event->taskId,
            'action' => $event->action,
            'subject_type' => 'attachment',
            'subject_id' => $event->attachmentId,
        ], $event->actorId, $event->old, $event->new);
    }

    /**
     * @param  array{project_id: string, task_id: string|null, action: string, subject_type: string, subject_id: string}  $what
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function write(array $what, ?string $actorId, array $old, array $new, ?TasksChanged $tasks = null): void
    {
        try {
            DB::transaction(function () use ($what, $actorId, $old, $new, $tasks): void {
                $activity = new Activity([...$what, 'old_values' => $old ?: null, 'new_values' => $new ?: null]);
                $activity->forceFill(['actor_id' => $actorId])->save();
                if ($tasks !== null && $tasks->ids !== []) {
                    $this->writeParts($activity, $tasks);
                }
            });
        } catch (Throwable $e) {
            // Not $e itself: the message of a query holds the values.
            report(new RuntimeException("The activity [{$what['action']}] of project [{$what['project_id']}] was not written: ".$e::class." [{$e->getCode()}]"));
        }
    }

    /** One row for each task, in one statement however many there are; the ids travel as one array. */
    private function writeParts(Activity $activity, TasksChanged $tasks): void
    {
        DB::insert(<<<'SQL'
            INSERT INTO activities (tenant_id, project_id, task_id, batch_id, actor_id, action, subject_type, subject_id, old_values, new_values)
            SELECT ?::uuid, ?::uuid, id, ?::uuid, ?::uuid, ?, 'task', id, ?::jsonb, ?::jsonb FROM unnest(?::uuid[]) AS id
            SQL, [
            $activity->tenant_id, $activity->project_id, $activity->id, $activity->actor_id, $tasks->action,
            json_encode($tasks->old, JSON_THROW_ON_ERROR), json_encode($tasks->new, JSON_THROW_ON_ERROR), '{'.implode(',', $tasks->ids).'}',
        ]);
    }
}
