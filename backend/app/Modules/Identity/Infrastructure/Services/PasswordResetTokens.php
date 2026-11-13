<?php

namespace App\Modules\Identity\Infrastructure\Services;

use App\Shared\Infrastructure\Cache\GlobalCache;

/**
 * Password reset tokens, kept in the shared cache (users are global, and a token is short-lived and used once).
 *
 * The token itself is only ever sent by e-mail: the cache holds its SHA-256 hash, so a copy of the cache is of no use.
 * A user has one valid token at a time (asking again replaces the earlier one), a token expires by itself, and using
 * it removes it.
 */
class PasswordResetTokens
{
    private const TOKEN_PATTERN = '/^[a-f0-9]{64}$/';

    public function __construct(private readonly GlobalCache $cache) {}

    /**
     * Makes a new token for the user and returns it (the only time it exists in clear text). It lives for
     * $minutes, or for the usual reset lifetime.
     */
    public function issue(string $userId, ?int $minutes = null): string
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);

        $previous = $this->cache->get($this->userKey($userId));

        if (is_string($previous)) {
            $this->cache->forget($this->tokenKey($previous));
        }

        $ttl = $this->ttl($minutes);
        $this->cache->put($this->tokenKey($hash), $userId, $ttl);
        $this->cache->put($this->userKey($userId), $hash, $ttl);

        return $token;
    }

    /**
     * The user a token was issued to, or null when it is unknown, expired, used or not shaped like a token.
     */
    public function userIdOf(string $token): ?string
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        $userId = $this->cache->get($this->tokenKey(hash('sha256', $token)));

        return is_string($userId) ? $userId : null;
    }

    /**
     * Removes the user's token, so it cannot be used again.
     */
    public function consume(string $userId): void
    {
        $hash = $this->cache->get($this->userKey($userId));

        if (is_string($hash)) {
            $this->cache->forget($this->tokenKey($hash));
        }

        $this->cache->forget($this->userKey($userId));
    }

    private function tokenKey(string $hash): string
    {
        return 'pwd_reset:'.$hash;
    }

    private function userKey(string $userId): string
    {
        return 'pwd_reset_user:'.$userId;
    }

    private function ttl(?int $minutes): int
    {
        return max(1, $minutes ?? (int) config('auth.password_reset.expire_minutes')) * 60;
    }
}
