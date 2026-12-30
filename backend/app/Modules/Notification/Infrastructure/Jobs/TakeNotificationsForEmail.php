<?php

namespace App\Modules\Notification\Infrastructure\Jobs;

use App\Modules\Notification\Infrastructure\Persistence\Models\Notification;
use App\Shared\Infrastructure\Queue\TenantScopedJob;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Takes the notifications of one person that wait for an email, all together, once the oldest has waited long enough
 * (config/notifications.php), and hands them to SendNotificationEmail. Taken is taken: they are marked in this transaction,
 * and the email is only sent after its commit, by a job that is never run twice. So an email may, rarely, be lost, but it is
 * not sent twice. There is one of these jobs for each notification; most find nothing left. The queue may run it twice.
 */
final class TakeNotificationsForEmail implements ShouldQueue, TenantScopedJob
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    public function __construct(public readonly string $userId, public readonly string $membershipId) {}

    public function handle(Dispatcher $jobs): void
    {
        // By the clock of the database, which wrote created_at.
        $minutes = (int) config('notifications.email_after_minutes');
        if ($this->waiting()->whereRaw('created_at <= clock_timestamp() - make_interval(mins => ?::int)', [$minutes])->doesntExist()) {
            return; // taken already, or the first of them has a job of its own that is still to come
        }
        /** @var list<string> $ids */
        $ids = $this->waiting()->orderBy('id')->lockForUpdate()->pluck('id')->all();
        if ($ids === []) {
            return; // another worker was faster
        }
        Notification::query()->whereKey($ids)->update(['email_taken_at' => now()]);
        $jobs->dispatch((new SendNotificationEmail($this->userId, $this->membershipId, $ids))->afterCommit());
    }

    /** @return Builder<Notification> */
    private function waiting(): Builder
    {
        return Notification::query()->where('tenant_user_id', $this->membershipId)->where('by_email', true)->whereNull('email_taken_at');
    }
}
