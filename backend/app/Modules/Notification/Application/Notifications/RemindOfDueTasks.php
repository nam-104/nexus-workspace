<?php

namespace App\Modules\Notification\Application\Notifications;

use App\Modules\Notification\Domain\NotificationType;
use App\Modules\Project\Contracts\WorkPlaces;

/**
 * Notifies who has a task that is due tomorrow and not finished. Once per task and date, however often it runs; a task moved
 * to another date is told again the day before that. Runs inside the tenant context.
 */
final class RemindOfDueTasks
{
    private const int CHUNK = 500;

    public function __construct(private readonly WorkPlaces $places, private readonly NotificationWriter $writer) {}

    /** @return int how many were notified */
    public function __invoke(): int
    {
        $tomorrow = now((string) config('notifications.timezone'))->addDay()->toDateString();
        $written = 0;
        foreach (array_chunk($this->places->assignedTasksDueOn($tomorrow), self::CHUNK) as $tasks) {
            $written += $this->writer->write(NotificationType::TaskDue, array_map(fn (array $task): array => [...$task, 'due_date' => $tomorrow], $tasks));
        }

        return $written;
    }
}
