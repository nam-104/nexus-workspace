<?php

namespace App\Shared\Infrastructure\Cache;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Validation shared by TenantCache and GlobalCache.
 *
 * Every entry must expire: a "forever" entry could never be reclaimed after TenantCache::flush() abandons its
 * version, so there is no way to write one through these classes.
 */
final class CacheInput
{
    private const KEY_PATTERN = '/^[A-Za-z0-9:._-]{1,200}$/';

    public static function key(string $key): string
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('A cache key must be 1-200 characters of letters, digits and : . _ -');
        }

        return $key;
    }

    /**
     * @return positive-int seconds
     */
    public static function ttlSeconds(DateInterval|int $ttl): int
    {
        $seconds = $ttl instanceof DateInterval
            ? (new DateTimeImmutable)->add($ttl)->getTimestamp() - (new DateTimeImmutable)->getTimestamp()
            : $ttl;

        if ($seconds < 1) {
            throw new InvalidArgumentException('A cache entry needs a time to live of at least one second.');
        }

        return $seconds;
    }
}
