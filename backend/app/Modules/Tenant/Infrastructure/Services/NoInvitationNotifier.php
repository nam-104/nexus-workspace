<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Application\Invitations\InvitationNotifier;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;

/**
 * Sends nothing. The mail of an invitation comes with step 5.4 of P2-05; until then an invitation can be made, listed,
 * renewed and revoked, but nobody is told of it.
 */
class NoInvitationNotifier implements InvitationNotifier
{
    public function send(Invitation $invitation, string $token): void
    {
        // Intentionally empty.
    }
}
