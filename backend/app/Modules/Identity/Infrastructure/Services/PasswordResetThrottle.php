<?php

namespace App\Modules\Identity\Infrastructure\Services;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

/**
 * Limits how often reset mails are requested and how often reset tokens are tried.
 *
 * A request from one address is refused outright (429) when the address is over its limit. For one e-mail address
 * from one address the answer stays the same as always (the request looks accepted) but no further mail is sent, so
 * the limit cannot be used to find out which addresses have an account. Keys hold hashes, never the e-mail itself.
 */
class PasswordResetThrottle
{
    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * @throws ThrottleRequestsException when the address is over its limit (429 with Retry-After)
     */
    public function ensureAddressNotLimited(string $scope, string $ip): void
    {
        $key = $this->addressKey($scope, $ip);

        if ($this->limiter->tooManyAttempts($key, $this->limit('per_ip'))) {
            throw new ThrottleRequestsException('Too many requests.', null, ['Retry-After' => (string) max(1, $this->limiter->availableIn($key))]);
        }

        $this->limiter->hit($key, $this->limit('decay_seconds'));
    }

    /**
     * Counts a request for an e-mail address from an address and says whether it may still cause a mail.
     */
    public function allowsMail(string $email, string $ip): bool
    {
        $key = 'pwd_reset:pair:'.hash('sha256', $email.'|'.$ip);
        $allowed = ! $this->limiter->tooManyAttempts($key, $this->limit('per_account_and_ip'));
        $this->limiter->hit($key, $this->limit('decay_seconds'));

        return $allowed;
    }

    private function addressKey(string $scope, string $ip): string
    {
        return 'pwd_reset:ip:'.$scope.':'.hash('sha256', $ip);
    }

    private function limit(string $name): int
    {
        return (int) config('auth.password_reset.'.$name);
    }
}
