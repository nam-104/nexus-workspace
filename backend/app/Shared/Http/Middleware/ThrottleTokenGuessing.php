<?php

namespace App\Shared\Http\Middleware;

use App\Shared\Contracts\AuditLogger;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Slows down someone guessing Bearer tokens: an address that has sent too many tokens that were refused (401) is
 * answered 429 with Retry-After for the rest of the window, whatever token it sends next.
 *
 * Only a request that carries a Bearer token counts, and only when the answer is 401, so a client that uses tokens
 * correctly, or a browser with a cookie session, is never counted. The limit is per address and generous (a whole
 * office may share one), and comes from config/auth.php (token_throttle). Runs before authentication (priority list in
 * bootstrap/app.php). Keys hold a hash of the address, never the address itself.
 */
class ThrottleTokenGuessing
{
    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() === null) {
            return $next($request);
        }

        $key = 'token-guess:'.hash('sha256', (string) $request->ip());
        $max = (int) config('auth.token_throttle.per_ip');

        if ($this->limiter->tooManyAttempts($key, $max)) {
            throw new ThrottleRequestsException('Too many refused tokens.', null, ['Retry-After' => (string) max(1, $this->limiter->availableIn($key))]);
        }

        $response = $next($request);

        // Recorded once, when the limit is reached, not for every refused request after it.
        if ($response->getStatusCode() === 401 && $this->limiter->hit($key, (int) config('auth.token_throttle.decay_seconds')) === $max) {
            $this->audit->record('auth.token_lockout', newValues: ['limit' => 'per_ip']);
        }

        return $response;
    }
}
