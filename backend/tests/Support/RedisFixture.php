<?php

namespace Tests\Support;

use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * Points the cache at the real Redis of the environment (docker compose locally, a service container in CI) and proves
 * it: the tests never run on the array or file store by accident. Each test gets its own random key prefix, so tests
 * never need FLUSHDB and never touch keys of a developer's data.
 *
 * NEXUS_REQUIRE_REDIS=1 (CI sets it) makes an unreachable Redis a failure instead of a skip.
 */
final class RedisFixture
{
    public static function useRealCache(): string
    {
        $prefix = 'test-'.Str::lower(Str::random(10)).'-';
        config(['cache.default' => 'redis', 'cache.prefix' => $prefix]);
        Cache::forgetDriver('redis');

        try {
            $reply = Redis::connection('cache')->ping();
        } catch (Throwable $e) {
            if (getenv('NEXUS_REQUIRE_REDIS')) {
                throw $e;
            }

            Assert::markTestSkipped('Redis is not reachable: '.$e->getMessage());
        }

        Assert::assertContains((string) $reply, ['PONG', '1'], 'Redis did not answer PING');
        Assert::assertSame('predis', config('database.redis.client'), 'the tests are meant to run on Predis');
        Assert::assertInstanceOf(RedisStore::class, Cache::store()->getStore(), 'the cache store is not Redis');

        return $prefix;
    }

    /**
     * The random key prefix of the running test.
     */
    public static function prefix(): string
    {
        return (string) config('cache.prefix');
    }

    /**
     * Value stored in Redis under the exact key (Laravel's cache prefix included), bypassing the cache classes.
     */
    public static function raw(string $prefix, string $key): mixed
    {
        return Redis::connection('cache')->get($prefix.$key);
    }

    /**
     * Seconds to live of the key in Redis: -1 when it never expires, -2 when it does not exist.
     */
    public static function ttl(string $prefix, string $key): int
    {
        return (int) Redis::connection('cache')->ttl($prefix.$key);
    }

    /**
     * Names of the Redis commands sent while the callback runs (lower case).
     *
     * @return list<string>
     */
    public static function commandsDuring(callable $callback): array
    {
        // Command events are off by default and only apply to connections created after they are enabled.
        Redis::enableEvents();
        Redis::purge('cache');
        Cache::forgetDriver('redis');

        $commands = [];
        Redis::connection('cache')->listen(function ($event) use (&$commands) {
            $commands[] = strtolower($event->command);
        });
        $callback();

        return $commands;
    }
}
