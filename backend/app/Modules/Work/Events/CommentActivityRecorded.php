<?php

namespace App\Modules\Work\Events;

/**
 * Somebody wrote, changed or deleted a comment on a task or a project. Never says what the comment says.
 *
 * Dispatched INSIDE the transaction of the action, like Project\Events\ProjectActivityRecorded and with the same rule: a
 * listener with outside I/O or a queued one (realtime, notifications, mail) MUST wait for the commit
 * (ShouldHandleEventsAfterCommit, ShouldQueueAfterCommit).
 */
final readonly class CommentActivityRecorded
{
    /**
     * @param  string  $action  comment.created, comment.updated or comment.deleted
     * @param  string|null  $taskId  null for a comment on the project itself
     * @param  string|null  $actorId  the user who did it, null when it was not a person
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<string>  $mentioned  the users it mentions now and did not before
     */
    public function __construct(
        public string $action,
        public string $projectId,
        public ?string $taskId,
        public string $commentId,
        public ?string $actorId,
        public array $old = [],
        public array $new = [],
        public array $mentioned = [],
    ) {}
}
