<?php

namespace App\Modules\Notification\Application\Notifications;

use App\Modules\Notification\Domain\NotificationType;
use App\Modules\Notification\Infrastructure\Jobs\AnnounceNotifications;
use App\Modules\Notification\Infrastructure\Persistence\Models\Notification;
use App\Modules\Notification\Infrastructure\Persistence\Models\NotificationPreference;
use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Project\Events\ProjectActivityRecorded;
use App\Modules\Work\Events\CommentActivityRecorded;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Contracts\Bus\Dispatcher;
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
 * reported. The realtime channels are told after the commit.
 */
final class NotifyPeople
{
    public function __construct(
        private readonly WorkPlaces $places,
        private readonly TenantContext $context,
        private readonly Dispatcher $jobs,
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
                $inApp = $this->write($type, $place, $this->places->viewersAt($place, $others), $actorId, $commentId);
                if ($inApp !== []) {
                    DB::afterCommit(fn () => $this->announce($inApp));
                }
            });
        } catch (Throwable $e) {
            // Not $e itself: the message of a query holds the values.
            report(new RuntimeException("The notifications [{$type->value}] of project [{$place->projectId}] were not written: ".$e::class." [{$e->getCode()}]"));
        }
    }

    /**
     * @param  array<string, string>  $people  user id => tenant membership id
     * @return list<string> the users who have a new one in the app
     */
    private function write(NotificationType $type, WorkPlace $place, array $people, ?string $actorId, ?string $commentId): array
    {
        $chosen = NotificationPreference::query()->where('type', $type)->whereIn('tenant_user_id', array_values($people))->get()->keyBy('tenant_user_id');
        $rows = [];
        foreach ($people as $membership) {
            $choice = $chosen->get($membership);
            [$inApp, $byEmail] = $choice === null ? [true, true] : [$choice->in_app, $choice->by_email];
            if ($inApp || $byEmail) {
                $rows[] = [
                    'id' => (new Notification)->newUniqueId(), 'tenant_id' => $this->context->current(), 'tenant_user_id' => $membership, 'type' => $type->value,
                    'project_id' => $place->projectId, 'task_id' => $place->taskId, 'comment_id' => $commentId, 'actor_id' => $actorId,
                    'in_app' => $inApp, 'by_email' => $byEmail,
                ];
            }
        }
        if ($rows === []) {
            return [];
        }
        // Whoever was told of the same thing before is left out by the unique indexes.
        Notification::query()->insertOrIgnore($rows);
        $told = Notification::query()->whereKey(array_column($rows, 'id'))->where('in_app', true)->pluck('tenant_user_id')->all();

        return array_keys(array_intersect($people, $told));
    }

    /**
     * The action is committed and stays so: a failure here is reported, not shown to who did it.
     *
     * @param  list<string>  $userIds
     */
    private function announce(array $userIds): void
    {
        try {
            $this->jobs->dispatch(new AnnounceNotifications($userIds));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
