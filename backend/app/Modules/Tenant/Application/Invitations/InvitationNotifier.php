<?php

namespace App\Modules\Tenant\Application\Invitations;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;

/**
 * Tells a person they were invited, with the link that holds the token. The token exists in clear text only here and in
 * what is sent: the invitation keeps its hash.
 *
 * Called after the transaction that made or renewed the invitation has committed, so nothing is sent for work that was
 * rolled back; it runs inside the tenant context.
 */
interface InvitationNotifier
{
    public function send(Invitation $invitation, string $token): void;
}
