<?php

namespace App\Modules\Notification\Infrastructure\Jobs;

use App\Modules\Notification\Domain\ChannelName;
use App\Modules\Notification\Infrastructure\Services\ChannelKeys;
use App\Modules\Notification\Infrastructure\Services\RealtimeServer;
use App\Shared\Infrastructure\Queue\TenantScopedJob;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells people, each on their own channel, that there is a new notification for them, so that the app reads the list again.
 * It says nothing else: what it is about is in the list, which checks what the person may see. The queue may run it twice.
 */
final class AnnounceNotifications implements ShouldQueue, TenantScopedJob
{
    use Queueable;

    public const string EVENT = 'notification.created';

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [2, 10];

    /** @param  list<string>  $userIds */
    public function __construct(public readonly array $userIds) {}

    public function handle(TenantContext $context, ChannelKeys $keys, RealtimeServer $server): void
    {
        $key = $keys->existing();
        if ($key === null) {
            return; // nobody in the tenant ever asked for a channel
        }
        $names = new ChannelName((string) $context->current(), $key);
        $server->publish(array_map($names->user(...), $this->userIds), self::EVENT);
    }
}
