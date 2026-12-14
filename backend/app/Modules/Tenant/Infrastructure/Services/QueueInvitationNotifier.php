<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Application\Invitations\InvitationNotifier;
use App\Modules\Tenant\Infrastructure\Jobs\SendInvitationMail;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;

/**
 * Queues the mail of an invitation. Only the id and the token go into the job: the worker reads the rest inside the tenant
 * the queue hook recorded.
 */
class QueueInvitationNotifier implements InvitationNotifier
{
    public function send(Invitation $invitation, string $token): void
    {
        SendInvitationMail::dispatch($invitation->id, $token);
    }
}
