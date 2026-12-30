<?php

namespace App\Modules\Notification\Infrastructure\Services;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;

/**
 * Speaks to the realtime server, from jobs only: it throws when the server does not answer, and the queue tries again. Who
 * dispatches such a job sees to it that this never fails the work behind it, also where the queue runs it at once.
 */
final class RealtimeServer
{
    public function __construct(private readonly BroadcastManager $broadcast) {}

    /**
     * @param  list<string>  $channels
     * @param  array<string, mixed>  $data
     */
    public function publish(array $channels, string $event, array $data = []): void
    {
        $this->broadcast->connection()->broadcast($channels, $event, $data);
    }

    /** Every connection that was signed in to a channel for this person (ChannelSigner names them). */
    public function disconnect(string $userId): void
    {
        $broadcaster = $this->broadcast->connection();
        if ($broadcaster instanceof PusherBroadcaster) { // not the log, nor nothing
            $broadcaster->getPusher()->terminateUserConnections($userId);
        }
    }
}
