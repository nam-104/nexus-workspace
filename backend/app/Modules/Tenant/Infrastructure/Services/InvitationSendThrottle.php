<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

/**
 * Limits what sends mail to a stranger, so the invitation routes cannot be used to spam an address:
 * - one person may send only so many invitations, and send invitations again, in a minute from one workspace;
 * - one invitation may be sent again only so many times in the window. Sending again does not raise the number of open
 *   invitations, so the limit of open invitations does not stop it.
 *
 * It is called by the controller, after sign-in, the workspace and the permission have been checked, so only people who may
 * invite are counted (a route middleware would run before those checks). The limits are read when a request comes. A
 * request over a limit is refused with 429 and Retry-After, and nothing is counted for it twice.
 */
class InvitationSendThrottle
{
    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * @throws ThrottleRequestsException when the person sent too much
     */
    public function beforeInviting(string $userId, string $tenantId): void
    {
        $this->pass([$this->person($userId, $tenantId)]);
    }

    /**
     * @throws ThrottleRequestsException when the person sent too much, or this invitation was sent again too often
     */
    public function beforeResending(string $userId, string $tenantId, string $invitationId): void
    {
        $this->pass([
            $this->person($userId, $tenantId),
            [
                'key' => "t:{$tenantId}:invitation:resend:{$invitationId}",
                'max' => max(1, (int) config('invitations.resend_per_invitation')),
                'decay' => max(1, (int) config('invitations.resend_decay_minutes')) * 60,
            ],
        ]);
    }

    /**
     * @return array{key: string, max: int, decay: int}
     */
    private function person(string $userId, string $tenantId): array
    {
        return ['key' => "t:{$tenantId}:invitation:send:{$userId}", 'max' => max(1, (int) config('invitations.send_per_minute')), 'decay' => 60];
    }

    /**
     * Refuses when any of the limits is used up; otherwise counts the request against all of them.
     *
     * @param  list<array{key: string, max: int, decay: int}>  $limits
     */
    private function pass(array $limits): void
    {
        foreach ($limits as $limit) {
            if ($this->limiter->tooManyAttempts($limit['key'], $limit['max'])) {
                throw new ThrottleRequestsException('Too many requests.', null, ['Retry-After' => (string) max(1, $this->limiter->availableIn($limit['key']))]);
            }
        }

        foreach ($limits as $limit) {
            $this->limiter->hit($limit['key'], $limit['decay']);
        }
    }
}
