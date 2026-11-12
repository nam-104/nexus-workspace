<?php

namespace App\Modules\Identity\Infrastructure\Services;

use App\Shared\Contracts\AuditLogger;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

/**
 * Limits failed logins, per (account, address) pair and per address.
 *
 * The pair key includes the address, so someone elsewhere cannot lock a victim out by failing on purpose; the address
 * key stops one address from trying many accounts. Only failures count, and a success clears the pair's counter.
 * Keys hold a hash, never the e-mail address itself. Limits come from config/auth.php (login_throttle).
 */
class LoginThrottle
{
    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws ThrottleRequestsException when either limit is used up (429 with Retry-After)
     */
    public function ensureNotLimited(string $email, string $ip): void
    {
        foreach ([[$this->pairKey($email, $ip), $this->limit('per_account_and_ip')], [$this->ipKey($ip), $this->limit('per_ip')]] as [$key, $max]) {
            if ($this->limiter->tooManyAttempts($key, $max)) {
                $seconds = max(1, $this->limiter->availableIn($key));

                throw new ThrottleRequestsException('Too many login attempts.', null, ['Retry-After' => (string) $seconds]);
            }
        }
    }

    public function hit(string $email, string $ip): void
    {
        $decay = $this->limit('decay_seconds');
        $pair = $this->limiter->hit($this->pairKey($email, $ip), $decay);
        $address = $this->limiter->hit($this->ipKey($ip), $decay);

        // Recorded once, when a limit is reached (not for every refused attempt after it). A sign-in belongs to no
        // workspace, so the entry has no tenant; the address is the request's.
        if ($pair === $this->limit('per_account_and_ip')) {
            $this->audit->record('auth.lockout', newValues: ['email' => $email, 'limit' => 'per_account_and_ip']);
        }
        if ($address === $this->limit('per_ip')) {
            $this->audit->record('auth.lockout', newValues: ['limit' => 'per_ip']);
        }
    }

    public function clear(string $email, string $ip): void
    {
        $this->limiter->clear($this->pairKey($email, $ip));
    }

    private function pairKey(string $email, string $ip): string
    {
        return 'login:pair:'.hash('sha256', $email.'|'.$ip);
    }

    private function ipKey(string $ip): string
    {
        return 'login:ip:'.hash('sha256', $ip);
    }

    private function limit(string $name): int
    {
        return (int) config('auth.login_throttle.'.$name);
    }
}
