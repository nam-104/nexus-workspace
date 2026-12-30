<?php

namespace App\Modules\Notification\Presentation\Console;

use App\Modules\Notification\Application\Notifications\RemindOfDueTasks;
use App\Shared\Infrastructure\Console\ForEachTenantOptions;
use App\Shared\Infrastructure\Console\RunsForEachTenant;
use Illuminate\Console\Command;

/**
 * Tells people of their tasks that are due tomorrow. Meant for 8:00 every day in the time zone of config/notifications.php;
 * nothing schedules it yet. Safe to run again.
 */
final class RemindOfDueTasksCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'notifications:remind-due-tasks '.ForEachTenantOptions::SIGNATURE;

    protected $description = 'Notify the assignees of tasks that are due tomorrow';

    public function handle(RemindOfDueTasks $remind): int
    {
        return $this->runForEachTenant(function (string $tenantId) use ($remind): void {
            $this->components->twoColumnDetail($tenantId, $remind().' notified');
        });
    }
}
