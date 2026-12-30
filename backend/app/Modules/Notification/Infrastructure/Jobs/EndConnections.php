<?php

namespace App\Modules\Notification\Infrastructure\Jobs;

use App\Modules\Notification\Infrastructure\Services\RealtimeServer;
use App\Shared\Infrastructure\Queue\PlatformJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Ends the realtime connections of a person. An account belongs to no tenant, and neither does a connection. */
final class EndConnections implements PlatformJob, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [2, 10];

    public function __construct(public readonly string $userId) {}

    public function handle(RealtimeServer $server): void
    {
        $server->disconnect($this->userId);
    }
}
