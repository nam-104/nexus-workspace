<?php

namespace App\Modules\Notification\Infrastructure\Jobs;

use App\Modules\Notification\Domain\ChannelName;
use App\Modules\Notification\Infrastructure\Services\ChannelKeys;
use App\Modules\Notification\Infrastructure\Services\RealtimeServer;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Shared\Infrastructure\Queue\TenantScopedJob;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells the realtime channels that something was done in a project, so whoever looks at it reads it again. The name of the
 * event is the action (task.moved); the data are ids only, never a title, a name or a value:
 *
 * - about the project (its settings, people, columns, labels, sprints; comments and files on it), on the channel of the
 *   project: {project_id, id}, id being what was acted on.
 * - about tasks (comments and files on them too), on the channel of the tasks of the project and on that of everybody who
 *   follows them (WorkPlaces::followersOf), never on that of the project, which people listen to who do not see every task:
 *   {project_id, task_id}, and the id of the comment or file. task_id is null when several tasks changed at once: which
 *   ones is not said, as not everybody who hears it sees them all.
 *
 * The queue may run it twice or late, so an event says that something changed and never what it is now.
 */
final class PublishActivity implements ShouldQueue, TenantScopedJob
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [2, 10];

    /**
     * @param  string|null  $subjectId  what was acted on, null when that is the tasks themselves
     * @param  list<string>  $taskIds  the tasks it is about; none is the project itself
     * @param  string|null  $formerAssigneeId  the user who had the tasks before
     */
    public function __construct(
        public readonly string $action,
        public readonly string $projectId,
        public readonly ?string $subjectId = null,
        public readonly array $taskIds = [],
        public readonly ?string $formerAssigneeId = null,
    ) {}

    public function handle(TenantContext $context, ChannelKeys $keys, WorkPlaces $places, RealtimeServer $server): void
    {
        // The key first, then who may be told, as in OpenChannels: whoever loses access in between is judged by what was,
        // but on the channels they are about to leave.
        $key = $keys->existing();
        if ($key === null) {
            return; // nobody in the tenant ever asked for a channel
        }
        $names = new ChannelName((string) $context->current(), $key);
        $id = $this->subjectId === null ? [] : ['id' => $this->subjectId];

        if ($this->taskIds === []) {
            $server->publish([$names->project($this->projectId)], $this->action, ['project_id' => $this->projectId, ...$id]);

            return;
        }
        $followers = $places->followersOf($this->projectId, $this->taskIds, $this->formerAssigneeId === null ? [] : [$this->formerAssigneeId]);
        $server->publish(
            [$names->projectTasks($this->projectId), ...array_map($names->user(...), $followers)],
            $this->action,
            ['project_id' => $this->projectId, 'task_id' => count($this->taskIds) === 1 ? $this->taskIds[0] : null, ...$id],
        );
    }
}
