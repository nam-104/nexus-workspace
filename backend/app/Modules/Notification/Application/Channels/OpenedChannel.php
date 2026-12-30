<?php

namespace App\Modules\Notification\Application\Channels;

/** A channel somebody may listen to, with what the realtime server wants to see before it lets their connection in. */
final readonly class OpenedChannel
{
    public const string TENANT = 'tenant';

    public const string USER = 'user';

    public const string PROJECT = 'project';

    public const string PROJECT_TASKS = 'project.tasks';

    public function __construct(public string $type, public string $name, public string $auth, public string $channelData) {}
}
