<?php

namespace App\Modules\Project\Events;

/**
 * Somebody did something in a project: to the project itself, a column, label or sprint of it, or a task. Dispatched once
 * for every action, after its audit entry.
 *
 * It is dispatched INSIDE the transaction of the action, which may still be rolled back. A listener that only writes to
 * the database, in a savepoint of its own, may run right away (the activities of the Work module do). Any other listener,
 * one with outside I/O or a queued one (realtime, notifications, mail), MUST wait for the commit:
 * ShouldHandleEventsAfterCommit, or ShouldQueueAfterCommit when it is queued. A listener that throws fails the action.
 *
 * The long texts people write (descriptions, the goal of a sprint) are not in here, only that they changed.
 */
final readonly class ProjectActivityRecorded
{
    /**
     * @param  string  $action  as in the audit log: task.moved, sprint.completed
     * @param  string  $subjectType  what was acted on: project, project_column, project_label, sprint or task
     * @param  string|null  $actorId  the user who did it, null when it was not a person
     * @param  array<string, mixed>  $old  what changed, before
     * @param  array<string, mixed>  $new  what changed, after, with the names a reader needs
     * @param  TasksChanged|null  $tasks  the tasks that changed along with it
     */
    public function __construct(
        public string $action,
        public string $projectId,
        public string $subjectType,
        public string $subjectId,
        public ?string $actorId,
        public array $old = [],
        public array $new = [],
        public ?TasksChanged $tasks = null,
    ) {}
}
