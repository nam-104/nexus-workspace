<?php

use App\Shared\Infrastructure\Cache\GlobalCache;
use App\Shared\Infrastructure\Cache\TenantCache;
use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Tests\Support\RedisFixture;

// Task P1-06.1: tenant cache on a real Redis (Predis). Every test runs on the Redis store under its own random prefix.

const TENANT_A = '0198a1c2-0000-7000-8000-00000000000a';
const TENANT_B = '0198a1c2-0000-7000-8000-00000000000b';

beforeEach(function () {
    RedisFixture::useRealCache();
});

/**
 * Runs the callback as the tenant (container and database session), like a request or a job does.
 *
 * @param  Closure(string): mixed  $callback
 */
function asCacheTenant(string $tenantId, Closure $callback): mixed
{
    return app(TenantContext::class)->run($tenantId, $callback);
}

it('runs on a real Redis through Predis, not on the array or file store', function () {
    asCacheTenant(TENANT_A, fn () => app(TenantCache::class)->put('probe', 'value', 60));

    expect(config('database.redis.client'))->toBe('predis')
        ->and(Cache::getDefaultDriver())->toBe('redis')
        ->and(RedisFixture::raw(RedisFixture::prefix(), 't:'.TENANT_A.':v0:probe'))->not->toBeNull();
})->group('tenant', 'redis');

it('stores entries under t:{tenant}:v{n}:{key}', function () {
    asCacheTenant(TENANT_A, function () {
        $cache = app(TenantCache::class);
        $cache->put('plans:list', ['a', 'b'], 60);

        expect($cache->get('plans:list'))->toBe(['a', 'b'])
            ->and($cache->has('plans:list'))->toBeTrue()
            ->and(RedisFixture::raw(RedisFixture::prefix(), 't:'.TENANT_A.':v0:plans:list'))->not->toBeNull();
    });
})->group('tenant', 'redis');

it('does not let one tenant read, overwrite or delete the entries of another', function () {
    asCacheTenant(TENANT_A, fn () => app(TenantCache::class)->put('shared-name', 'from A', 60));

    asCacheTenant(TENANT_B, function () {
        $cache = app(TenantCache::class);

        expect($cache->get('shared-name'))->toBeNull()
            ->and($cache->has('shared-name'))->toBeFalse();

        $cache->put('shared-name', 'from B', 60);
        $cache->forget('shared-name');
        $cache->flush();
    });

    asCacheTenant(TENANT_A, fn () => expect(app(TenantCache::class)->get('shared-name'))->toBe('from A'));

    asCacheTenant(TENANT_B, fn () => app(TenantCache::class)->put('shared-name', 'from B again', 60));
    asCacheTenant(TENANT_A, fn () => expect(app(TenantCache::class)->get('shared-name'))->toBe('from A'));
})->group('tenant', 'sec', 'redis');

it('reads and writes several entries in one go, under the same keys, times to live and tenant as one by one', function () {
    asCacheTenant(TENANT_A, function () {
        $cache = app(TenantCache::class);
        $cache->put('one', 'a', 60);
        $cache->putMany(['two' => ['b'], 'three' => 'c'], 90);

        expect($cache->many(['three', 'none', 'one', 'two']))->toBe(['three' => 'c', 'none' => null, 'one' => 'a', 'two' => ['b']])
            ->and($cache->get('two'))->toBe(['b'])
            ->and($cache->many([]))->toBe([])
            ->and($cache->putMany([], 60))->toBeTrue();
    });

    expect(RedisFixture::ttl(RedisFixture::prefix(), 't:'.TENANT_A.':v0:three'))->toBeGreaterThan(0)->toBeLessThanOrEqual(90);
    asCacheTenant(TENANT_B, fn () => expect(app(TenantCache::class)->many(['one', 'two']))->toBe(['one' => null, 'two' => null]));

    asCacheTenant(TENANT_A, function () {
        app(TenantCache::class)->flush();
        expect(app(TenantCache::class)->many(['one', 'two']))->toBe(['one' => null, 'two' => null])
            ->and(fn () => app(TenantCache::class)->many(['ok', 'not ok']))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(TenantCache::class)->putMany(['ok' => 1, 'a*' => 2], 60))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(TenantCache::class)->putMany(['ok' => 1], 0))->toThrow(InvalidArgumentException::class);
    });
})->group('tenant', 'sec', 'redis');

it('cannot be pointed at another tenant by the key', function () {
    asCacheTenant(TENANT_B, fn () => app(TenantCache::class)->put('secret', 'B data', 60));

    asCacheTenant(TENANT_A, function () {
        $cache = app(TenantCache::class);

        // A key that spells another tenant's full key is only a longer key inside A's own namespace.
        expect($cache->get('t:'.TENANT_B.':v0:secret'))->toBeNull();
        $cache->put('t:'.TENANT_B.':v0:secret', 'planted by A', 60);
    });

    asCacheTenant(TENANT_B, fn () => expect(app(TenantCache::class)->get('secret'))->toBe('B data'));
    expect(RedisFixture::raw(RedisFixture::prefix(), 't:'.TENANT_A.':v0:t:'.TENANT_B.':v0:secret'))->not->toBeNull();
})->group('tenant', 'sec', 'redis');

it('throws when there is no tenant context', function (Closure $call) {
    $cache = app(TenantCache::class);

    $call($cache);
})->with([
    'get' => [fn (TenantCache $c) => $c->get('k')],
    'has' => [fn (TenantCache $c) => $c->has('k')],
    'put' => [fn (TenantCache $c) => $c->put('k', 'v', 60)],
    'add' => [fn (TenantCache $c) => $c->add('k', 'v', 60)],
    'remember' => [fn (TenantCache $c) => $c->remember('k', 60, fn () => 'v')],
    'many' => [fn (TenantCache $c) => $c->many(['k'])],
    'putMany' => [fn (TenantCache $c) => $c->putMany(['k' => 'v'], 60)],
    'forget' => [fn (TenantCache $c) => $c->forget('k')],
    'flush' => [fn (TenantCache $c) => $c->flush()],
])->throws(TenantContextNotFoundException::class)->group('tenant', 'sec', 'redis');

it('refuses a context whose tenant id is not a UUID', function (string $badId) {
    app()->instance('current_tenant_id', $badId);

    try {
        app(TenantCache::class)->get('k');
    } finally {
        app()->forgetInstance('current_tenant_id');
    }
})->with([
    'separator' => ['tenant:evil'],
    'path' => ['../other'],
    'wildcard' => ['*'],
    'empty uuid look-alike' => ['0198a1c2-0000-7000-8000-00000000000'],
])->throws(InvalidArgumentException::class)->group('tenant', 'sec', 'redis');

it('refuses keys that are empty, too long or contain unsafe characters', function (string $key) {
    asCacheTenant(TENANT_A, fn () => app(TenantCache::class)->get($key));
})->with([
    'empty' => [''],
    'space' => ['a b'],
    'newline' => ["a\nb"],
    'glob' => ['a*'],
    'slash' => ['a/b'],
    'too long' => [str_repeat('a', 201)],
])->throws(InvalidArgumentException::class)->group('tenant', 'sec', 'redis');

it('only accepts entries that expire', function (int $ttl) {
    asCacheTenant(TENANT_A, fn () => app(TenantCache::class)->put('k', 'v', $ttl));
})->with([0, -5])->throws(InvalidArgumentException::class)->group('tenant', 'redis');

it('gives every entry a time to live in Redis', function () {
    asCacheTenant(TENANT_A, function () {
        $cache = app(TenantCache::class);
        $cache->put('by-seconds', 1, 120);
        $cache->put('by-interval', 1, new DateInterval('PT10M'));
        $cache->add('by-add', 1, 90);
        $cache->remember('by-remember', 45, fn () => 1);
    });

    foreach (['by-seconds' => 120, 'by-interval' => 600, 'by-add' => 90, 'by-remember' => 45] as $key => $max) {
        $ttl = RedisFixture::ttl(RedisFixture::prefix(), 't:'.TENANT_A.':v0:'.$key);
        expect($ttl)->toBeGreaterThan(0)->toBeLessThanOrEqual($max);
    }
})->group('tenant', 'redis');

it('stores a missing entry once with add and remember', function () {
    asCacheTenant(TENANT_A, function () {
        $cache = app(TenantCache::class);
        $calls = 0;

        expect($cache->add('once', 'first', 60))->toBeTrue()
            ->and($cache->add('once', 'second', 60))->toBeFalse()
            ->and($cache->get('once'))->toBe('first');

        $make = function () use (&$calls) {
            $calls++;

            return 'built';
        };
        $cache->remember('built', 60, $make);
        $cache->remember('built', 60, $make);

        expect($calls)->toBe(1);
    });
})->group('tenant', 'redis');

it('flushes one tenant by moving to a new version, and leaves the others alone', function () {
    asCacheTenant(TENANT_A, fn () => app(TenantCache::class)->put('k', 'A1', 60));
    asCacheTenant(TENANT_B, fn () => app(TenantCache::class)->put('k', 'B1', 60));

    asCacheTenant(TENANT_A, function () {
        $cache = app(TenantCache::class);
        $cache->flush();

        expect($cache->get('k'))->toBeNull();
        $cache->put('k', 'A2', 60);
        expect($cache->get('k'))->toBe('A2');
    });

    asCacheTenant(TENANT_B, fn () => expect(app(TenantCache::class)->get('k'))->toBe('B1'));

    // The old version is abandoned, not deleted: it disappears with its time to live.
    expect(RedisFixture::raw(RedisFixture::prefix(), 't:'.TENANT_A.':v0:k'))->not->toBeNull()
        ->and(RedisFixture::raw(RedisFixture::prefix(), 't:'.TENANT_A.':v1:k'))->not->toBeNull()
        ->and(RedisFixture::ttl(RedisFixture::prefix(), 't:'.TENANT_A.':version'))->toBe(-1);
})->group('tenant', 'sec', 'redis');

it('never scans, lists or wipes Redis, whatever it does', function () {
    $commands = RedisFixture::commandsDuring(function () {
        asCacheTenant(TENANT_A, function () {
            $cache = app(TenantCache::class);
            $cache->put('k', 1, 60);
            $cache->get('k');
            $cache->forget('k');
            $cache->flush();
            $cache->flush();
        });
        app(GlobalCache::class)->put('g', 1, 60);
    });

    expect($commands)->not->toBeEmpty()
        ->and(array_intersect($commands, ['keys', 'scan', 'flushdb', 'flushall']))->toBe([]);
})->group('tenant', 'sec', 'redis');

it('does not carry the cache of one context into the next', function () {
    asCacheTenant(TENANT_A, fn () => app(TenantCache::class)->put('k', 'A', 60));

    expect(fn () => app(TenantCache::class)->get('k'))->toThrow(TenantContextNotFoundException::class);

    asCacheTenant(TENANT_B, fn () => expect(app(TenantCache::class)->get('k'))->toBeNull());
    expect(fn () => app(TenantCache::class)->get('k'))->toThrow(TenantContextNotFoundException::class);
})->group('tenant', 'sec', 'redis');

it('keeps the global cache apart from every tenant', function () {
    $global = app(GlobalCache::class);
    $global->put('catalog', ['STARTER'], 60);

    // No tenant context needed, and the entry sits under g:, not under a tenant key.
    expect($global->get('catalog'))->toBe(['STARTER'])
        ->and(RedisFixture::raw(RedisFixture::prefix(), 'g:catalog'))->not->toBeNull();

    asCacheTenant(TENANT_A, function () {
        $cache = app(TenantCache::class);

        expect($cache->get('catalog'))->toBeNull();
        $cache->put('catalog', 'tenant copy', 60);
        $cache->flush();
    });

    expect($global->get('catalog'))->toBe(['STARTER']);
    $global->forget('catalog');
    asCacheTenant(TENANT_A, fn () => expect(app(TenantCache::class)->get('catalog'))->toBeNull());
})->group('tenant', 'sec', 'redis');

it('validates global cache keys and time to live too', function () {
    $global = app(GlobalCache::class);

    expect(fn () => $global->put('bad key', 1, 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $global->put('ok', 1, 0))->toThrow(InvalidArgumentException::class)
        ->and($global->remember('lazy', 30, fn () => 'x'))->toBe('x')
        ->and(RedisFixture::ttl(RedisFixture::prefix(), 'g:lazy'))->toBeGreaterThan(0);
})->group('tenant', 'redis');
