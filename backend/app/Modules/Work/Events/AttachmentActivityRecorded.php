<?php

namespace App\Modules\Work\Events;

/**
 * Somebody attached a file to a task, a project or a comment, or deleted one. Says the name of the file, never what is in
 * it nor where it is kept.
 *
 * Dispatched INSIDE the transaction of the action, like Project\Events\ProjectActivityRecorded and with the same rule: a
 * listener with outside I/O or a queued one (realtime, notifications, mail) MUST wait for the commit
 * (ShouldHandleEventsAfterCommit, ShouldQueueAfterCommit).
 */
final readonly class AttachmentActivityRecorded
{
    /**
     * @param  string  $action  attachment.created or attachment.deleted
     * @param  string|null  $taskId  null for a file on the project itself or on a comment on it
     * @param  string|null  $actorId  the user who did it, null when it was not a person
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function __construct(
        public string $action,
        public string $projectId,
        public ?string $taskId,
        public string $attachmentId,
        public ?string $actorId,
        public array $old = [],
        public array $new = [],
    ) {}
}
