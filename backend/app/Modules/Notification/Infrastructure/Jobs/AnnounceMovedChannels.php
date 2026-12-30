<?php

namespace App\Modules\Notification\Infrastructure\Jobs;

use App\Modules\Notification\Infrastructure\Services\RealtimeServer;
use App\Shared\Infrastructure\Queue\TenantScopedJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells everybody on the channels a tenant left to ask for the new ones. It says nothing else: who just lost their access is
 * still listening there.
 */
final class AnnounceMovedChannels implements ShouldQueue, TenantScopedJob
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [2, 10];

    public const string EVENT = 'channel.rotated';

    /** @param list<string> $channels */
    public function __construct(public readonly array $channels) {}

    public function handle(RealtimeServer $server): void
    {
        $server->publish($this->channels, self::EVENT);
    }
}
