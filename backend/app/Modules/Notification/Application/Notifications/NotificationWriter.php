<?php

namespace App\Modules\Notification\Application\Notifications;

use App\Modules\Notification\Domain\NotificationType;
use App\Modules\Notification\Infrastructure\Jobs\AnnounceNotifications;
use App\Modules\Notification\Infrastructure\Jobs\TakeNotificationsForEmail;
use App\Modules\Notification\Infrastructure\Persistence\Models\Notification;
use App\Modules\Notification\Infrastructure\Persistence\Models\NotificationPreference;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes notifications of one type by the channels each person chose, in the caller's transaction, and after its commit
 * tells the realtime channels and has the emails prepared. Whoever was told of the same thing before gets no second one.
 */
final class NotificationWriter
{
    /** The delay of a job is in whole seconds: without this it could run just before the wait is over. */
    private const int MARGIN = 5;

    public function __construct(private readonly TenantContext $context, private readonly Dispatcher $jobs) {}

    /**
     * @param  list<array{user_id: string, membership_id: string, project_id: string, task_id: string|null, comment_id?: string|null, due_date?: string|null}>  $news
     * @return int how many were written
     */
    public function write(NotificationType $type, array $news, ?string $actorId = null): int
    {
        $chosen = NotificationPreference::query()->where('type', $type)->whereIn('tenant_user_id', array_unique(array_column($news, 'membership_id')))->get()->keyBy('tenant_user_id');
        $rows = [];
        foreach ($news as $new) {
            $choice = $chosen->get($new['membership_id']);
            [$inApp, $byEmail] = $choice === null ? [true, true] : [$choice->in_app, $choice->by_email];
            if ($inApp || $byEmail) {
                $rows[] = [
                    'id' => (new Notification)->newUniqueId(), 'tenant_id' => $this->context->current(), 'tenant_user_id' => $new['membership_id'], 'type' => $type->value,
                    'project_id' => $new['project_id'], 'task_id' => $new['task_id'], 'comment_id' => $new['comment_id'] ?? null, 'due_date' => $new['due_date'] ?? null,
                    'actor_id' => $actorId, 'in_app' => $inApp, 'by_email' => $byEmail,
                ];
            }
        }
        if ($rows === []) {
            return 0;
        }
        // Whoever was told of the same thing before is left out by the unique indexes.
        Notification::query()->insertOrIgnore($rows);
        $written = Notification::query()->whereKey(array_column($rows, 'id'))->get(['id', 'tenant_user_id', 'in_app', 'by_email']);

        $people = array_column($news, 'membership_id', 'user_id');
        $inApp = array_keys(array_intersect($people, $written->where('in_app', true)->pluck('tenant_user_id')->all()));
        $byEmail = array_intersect($people, $written->where('by_email', true)->pluck('tenant_user_id')->all());
        if ($written->isNotEmpty()) {
            DB::afterCommit(fn () => $this->announce($inApp, $byEmail));
        }

        return $written->count();
    }

    /**
     * What was done is committed and stays so: a failure here is reported, not shown to who did it.
     *
     * @param  list<string>  $inApp  user ids
     * @param  array<string, string>  $byEmail  user id => tenant membership id
     */
    private function announce(array $inApp, array $byEmail): void
    {
        try {
            if ($inApp !== []) {
                $this->jobs->dispatch(new AnnounceNotifications($inApp));
            }
        } catch (Throwable $e) {
            report($e);
        }
        try {
            foreach ($byEmail as $userId => $membershipId) {
                // One for each, not only for the first: the wait of a lost job would otherwise never end.
                $this->jobs->dispatch((new TakeNotificationsForEmail($userId, $membershipId))->delay((int) config('notifications.email_after_minutes') * 60 + self::MARGIN));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
