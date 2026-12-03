<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

/**
 * Limits how often one address may ask about an invitation or accept one (the two routes that need no sign-in and are
 * opened with a token). A request over the limit is refused outright with 429 and Retry-After. Every call counts, the
 * good ones too: the token cannot be guessed, but the routes must not be a free place to try. The key holds a hash of the
 * address, never the address.
 */
class InvitationThrottle
{
    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * @throws ThrottleRequestsException when the address is over its limit (429 with Retry-After)
     */
    public function hit(string $ip): void
    {
        $key = 'invitation:public:'.hash('sha256', $ip);

        if ($this->limiter->tooManyAttempts($key, (int) config('invitations.public_per_ip'))) {
            throw new ThrottleRequestsException('Too many requests.', null, ['Retry-After' => (string) max(1, $this->limiter->availableIn($key))]);
        }

        $this->limiter->hit($key, (int) config('invitations.public_decay_seconds'));
    }
}
