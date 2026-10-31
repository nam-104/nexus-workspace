<?php

namespace App\Shared\Infrastructure\Cache;

use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use App\Shared\MultiTenancy\TenantContext;
use Closure;
use DateInterval;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The only way module code reads or writes cache for a tenant.
 *
 * Entries live under `t:{tenant_id}:v{version}:{key}`. The tenant comes from the running TenantContext, never from a
 * caller argument, so one tenant cannot name another tenant's entries; without a context every call throws.
 *
 * flush() does not delete anything: it bumps the tenant's version, so every earlier entry becomes unreachable at
 * once and expires on its own (all entries have a TTL). That keeps a flush O(1) and avoids KEYS/FLUSHDB/FLUSHALL,
 * which would scan or wipe the entries of every tenant. For data that belongs to no tenant use GlobalCache.
 */
final class TenantCache
{
    public function __construct(
        private readonly Factory $stores,
        private readonly TenantContext $context,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store()->get($this->entryKey($key), $default);
    }

    public function has(string $key): bool
    {
        return $this->store()->has($this->entryKey($key));
    }

    public function put(string $key, mixed $value, DateInterval|int $ttl): bool
    {
        return $this->store()->put($this->entryKey($key), $value, CacheInput::ttlSeconds($ttl));
    }

    /**
     * Stores the value only when the key is free. Returns whether it was stored.
     */
    public function add(string $key, mixed $value, DateInterval|int $ttl): bool
    {
        return $this->store()->add($this->entryKey($key), $value, CacheInput::ttlSeconds($ttl));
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

    /**
     * Makes every entry of the current tenant unreachable (see the class comment). Other tenants are untouched.
     */
    public function flush(): void
    {
        $this->store()->increment($this->versionKey($this->tenantId()));
    }

    private function store(): Repository
    {
        return $this->stores->store();
    }

    private function entryKey(string $key): string
    {
        $key = CacheInput::key($key);
        $tenantId = $this->tenantId();
        $version = (int) $this->store()->get($this->versionKey($tenantId), 0);

        return "t:{$tenantId}:v{$version}:{$key}";
    }

    private function versionKey(string $tenantId): string
    {
        return "t:{$tenantId}:version";
    }

    private function tenantId(): string
    {
        $tenantId = $this->context->current() ?? throw new TenantContextNotFoundException('Tenant cache needs a tenant context.');

        // The id ends up in a key; anything but a UUID could change which keys are addressed.
        if (! Str::isUuid($tenantId)) {
            throw new InvalidArgumentException('The tenant id of the context is not a UUID.');
        }

        return strtolower($tenantId);
    }
}
