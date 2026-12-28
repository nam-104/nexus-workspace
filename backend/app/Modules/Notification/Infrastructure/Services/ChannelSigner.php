<?php

namespace App\Modules\Notification\Infrastructure\Services;

use App\Modules\Notification\Application\Channels\OpenedChannel;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use LogicException;

/**
 * Signs a connection in to a private channel, the way the realtime server checks it (the Pusher protocol).
 *
 * The signature names the person too (user_id): without it the server would not know whose connection it is, and could not
 * end those of a person. Signed with the settings of the "reverb" connection also where events go elsewhere (the log).
 */
final class ChannelSigner
{
    public function __construct(private readonly BroadcastManager $broadcast) {}

    public function sign(string $type, string $channel, string $socketId, string $userId): OpenedChannel
    {
        $broadcaster = $this->broadcast->connection('reverb');
        if (! $broadcaster instanceof PusherBroadcaster) {
            throw new LogicException('The "reverb" broadcast connection does not use the reverb driver.');
        }
        /** @var array{auth: string, channel_data: string} $signed */
        $signed = json_decode($broadcaster->getPusher()->authorizeChannel($channel, $socketId, json_encode(['user_id' => $userId], JSON_THROW_ON_ERROR)), true, flags: JSON_THROW_ON_ERROR);

        return new OpenedChannel($type, $channel, $signed['auth'], $signed['channel_data']);
    }
}
