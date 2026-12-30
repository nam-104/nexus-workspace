<?php

namespace App\Modules\Notification\Application\Channels;

use App\Modules\Notification\Domain\ChannelName;
use App\Modules\Notification\Infrastructure\Services\ChannelKeys;
use App\Modules\Notification\Infrastructure\Services\ChannelSigner;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Http\Request;

/**
 * Signs a connection of the caller in to the channels they may listen to: that of the tenant, their own, and those of a project
 * when they name one. Runs inside the tenant context.
 *
 * The channel key is read BEFORE anything is asked about the caller, their membership once more included (IdentifyTenant
 * asked before). Who takes a right away changes the key in the same transaction, or
 * once more after the permission cache was told when the right came from a role (ChannelMoves). So whoever gets the new key here was
 * judged after the change; judged before it, they hold the old key, which opens nothing any more. The other way round,
 * somebody who loses their place in between would be signed in to the new channels, for good.
 */
final class OpenChannels
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ChannelKeys $keys,
        private readonly ChannelSigner $signer,
        private readonly MembershipVerifier $memberships,
        private readonly WorkPlaces $places,
    ) {}

    /** @return list<OpenedChannel> */
    public function __invoke(Request $request, string $socketId, ?string $projectId): array
    {
        $tenantId = (string) $this->context->current();
        $userId = (string) $request->user()?->getAuthIdentifier();
        $names = new ChannelName($tenantId, $this->keys->current());

        if (! $this->memberships->isActiveMember($tenantId, $userId)) {
            throw new BusinessException('not_a_member', 'You are not a member of this workspace.', 403);
        }
        $channels = [OpenedChannel::TENANT => $names->tenant(), OpenedChannel::USER => $names->user($userId)];

        if ($projectId !== null) {
            $place = $this->places->project($request, $projectId);
            $channels[OpenedChannel::PROJECT] = $names->project($place->projectId);
            if ($this->places->seesEveryTask($request, $place)) {
                $channels[OpenedChannel::PROJECT_TASKS] = $names->projectTasks($place->projectId);
            }
        }

        return array_map(
            fn (string $type, string $name): OpenedChannel => $this->signer->sign($type, $name, $socketId, $userId),
            array_keys($channels), array_values($channels),
        );
    }
}
