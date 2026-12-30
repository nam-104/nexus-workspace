<?php

namespace App\Modules\Notification\Application\Notifications;

use App\Modules\Notification\Domain\NotificationType;
use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Project\Events\ProjectActivityRecorded;
use App\Modules\Work\Events\CommentActivityRecorded;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Listens to what is done in projects and notifies the people it concerns: who is given a task, and who is mentioned in a
 * comment for the first time. Not who does it themselves, not who cannot see the place, and not who turned both channels
 * off.
 *
 * The rows are written in the transaction of the action, so a committed action never loses them and one that is rolled back
 * leaves none. They have a savepoint of their own: when that fails, the action goes on without them and the failure is
 * reported. NotificationWriter tells the realtime channels and has the emails
 * prepared after the commit.
 */
final class NotifyPeople
{
    public function __construct(
        private readonly WorkPlaces $places,
        private readonly NotificationWriter $writer,
    ) {}

    public function ofProject(ProjectActivityRecorded $event): void
    {
        // Of a task that changes, the event has only what changed: the same assignee again is not in it.
        $assignee = $event->subjectType === 'task' ? ($event->new['assignee_id'] ?? null) : null;
        if (is_string($assignee)) {
            $this->tell(NotificationType::TaskAssigned, new WorkPlace($event->projectId, $event->subjectId), [$assignee], $event->actorId);
        }
    }

    public function ofComment(CommentActivityRecorded $event): void
    {
        $this->tell(NotificationType::CommentMentioned, new WorkPlace($event->projectId, $event->taskId), $event->mentioned, $event->actorId, $event->commentId);
    }

    /** @param  list<string>  $userIds */
    private function tell(NotificationType $type, WorkPlace $place, array $userIds, ?string $actorId, ?string $commentId = null): void
    {
        $others = array_values(array_diff(array_map(strtolower(...), $userIds), [$actorId]));
        if ($others === []) {
            return;
        }
        try {
            DB::transaction(function () use ($type, $place, $others, $actorId, $commentId): void {
                $news = [];
                foreach ($this->places->viewersAt($place, $others) as $userId => $membershipId) {
                    $news[] = ['user_id' => $userId, 'membership_id' => $membershipId, 'project_id' => $place->projectId, 'task_id' => $place->taskId, 'comment_id' => $commentId];
                }
                $this->writer->write($type, $news, $actorId);
            });
        } catch (Throwable $e) {
            // Not $e itself: the message of a query holds the values.
            report(new RuntimeException("The notifications [{$type->value}] of project [{$place->projectId}] were not written: ".$e::class." [{$e->getCode()}]"));
        }
    }
}
