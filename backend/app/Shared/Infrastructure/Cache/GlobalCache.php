<?php

namespace App\Shared\Infrastructure\Cache;

use Closure;
use DateInterval;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;

/**
 * Cache for data that belongs to no tenant (plan catalog, feature definitions, ...). Entries live under `g:` and
 * never under a tenant key. Deliberately a separate class with the same small API: code that holds tenant data must
 * use TenantCache, and picking this one by mistake is visible in review and in the imports.
 */
final class GlobalCache
{
    public function __construct(private readonly Factory $stores) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store()->get($this->entryKey($key), $default);
    }

    public function put(string $key, mixed $value, DateInterval|int $ttl): bool
    {
        return $this->store()->put($this->entryKey($key), $value, CacheInput::ttlSeconds($ttl));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function remember(string $key, DateInterval|int $ttl, Closure $callback): mixed
    {
        return $this->store()->remember($this->entryKey($key), CacheInput::ttlSeconds($ttl), $callback);
    }

    public function forget(string $key): bool
    {
        return $this->store()->forget($this->entryKey($key));
    }

    private function store(): Repository
    {
        return $this->stores->store();
    }

    private function entryKey(string $key): string
    {
        return 'g:'.CacheInput::key($key);
    }
}
