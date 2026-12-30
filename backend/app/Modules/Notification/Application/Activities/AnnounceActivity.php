<?php

namespace App\Modules\Notification\Application\Activities;

use App\Modules\Notification\Infrastructure\Jobs\PublishActivity;
use App\Modules\Project\Events\ProjectActivityRecorded;
use App\Modules\Work\Events\AttachmentActivityRecorded;
use App\Modules\Work\Events\CommentActivityRecorded;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Throwable;

/**
 * Listens to what is done in projects and has the realtime channels told, once it is committed: an action that is rolled
 * back is never heard of. Takes only ids from the events; names and values stay behind (see PublishActivity).
 */
final class AnnounceActivity implements ShouldHandleEventsAfterCommit
{
    public function __construct(private readonly Dispatcher $jobs) {}

    public function ofProject(ProjectActivityRecorded $event): void
    {
        if ($event->subjectType === 'task') {
            // Who had the task until now is told too: it leaves their list.
            $had = $event->old['assignee_id'] ?? null;
            $this->publish(new PublishActivity($event->action, $event->projectId, taskIds: [$event->subjectId], formerAssigneeId: is_string($had) ? $had : null));

            return;
        }
        $this->publish(new PublishActivity($event->action, $event->projectId, $event->subjectId));

        if ($event->tasks !== null && $event->tasks->ids !== []) {
            $had = $event->tasks->old['assignee_id'] ?? null;
            $this->publish(new PublishActivity($event->tasks->action, $event->projectId, taskIds: $event->tasks->ids, formerAssigneeId: is_string($had) ? $had : null));
        }
    }

    public function ofComment(CommentActivityRecorded $event): void
    {
        $this->publish(new PublishActivity($event->action, $event->projectId, $event->commentId, $event->taskId === null ? [] : [$event->taskId]));
    }

    public function ofAttachment(AttachmentActivityRecorded $event): void
    {
        $this->publish(new PublishActivity($event->action, $event->projectId, $event->attachmentId, $event->taskId === null ? [] : [$event->taskId]));
    }

    /** The action is committed and stays so: a failure here is reported, not shown to who did it. */
    private function publish(PublishActivity $job): void
    {
        try {
            $this->jobs->dispatch($job);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
