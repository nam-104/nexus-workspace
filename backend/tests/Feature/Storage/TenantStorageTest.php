<?php

use App\Shared\Infrastructure\Storage\GlobalStorage;
use App\Shared\Infrastructure\Storage\TenantStorage;
use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use PHPUnit\Framework\Assert;
use Tests\Support\TenantRun;
use Tests\Support\ThrowawayDisk;

// Task P1-06.2: tenant storage on a local disk placed in a throw-away folder.

const STORAGE_TENANT_A = '0198a1c2-0000-7000-8000-00000000000a';
const STORAGE_TENANT_B = '0198a1c2-0000-7000-8000-00000000000b';

beforeEach(fn () => ThrowawayDisk::create());
afterEach(fn () => ThrowawayDisk::destroy());

it('keeps a tenant file under tenants/{tenant}/', function () {
    TenantRun::as(STORAGE_TENANT_A, function () {
        $storage = app(TenantStorage::class);
        $storage->put('reports/2026/q1.txt', 'quarter one');

        expect($storage->get('reports/2026/q1.txt'))->toBe('quarter one')
            ->and($storage->exists('reports/2026/q1.txt'))->toBeTrue()
            ->and($storage->files('reports'))->toBe(['reports/2026/q1.txt']);
    });

    expect(file_get_contents(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_A.'/reports/2026/q1.txt')))->toBe('quarter one');
})->group('tenant');

it('does not let one tenant read, overwrite, list or delete the files of another', function () {
    TenantRun::as(STORAGE_TENANT_A, fn () => app(TenantStorage::class)->put('contract.txt', 'from A'));

    TenantRun::as(STORAGE_TENANT_B, function () {
        $storage = app(TenantStorage::class);

        expect($storage->exists('contract.txt'))->toBeFalse()
            ->and($storage->get('contract.txt'))->toBeNull()
            ->and($storage->files())->toBe([]);

        $storage->delete('contract.txt');
        $storage->put('contract.txt', 'from B');
    });

    TenantRun::as(STORAGE_TENANT_A, fn () => expect(app(TenantStorage::class)->get('contract.txt'))->toBe('from A'));
    expect(file_get_contents(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_B.'/contract.txt')))->toBe('from B');

    // B deleting its own file leaves A's file alone.
    TenantRun::as(STORAGE_TENANT_B, fn () => app(TenantStorage::class)->delete('contract.txt'));
    expect(file_exists(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_A.'/contract.txt')))->toBeTrue()
        ->and(file_exists(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_B.'/contract.txt')))->toBeFalse();
})->group('tenant', 'sec');

it('cannot be pointed at another tenant folder by the path', function () {
    TenantRun::as(STORAGE_TENANT_B, fn () => app(TenantStorage::class)->put('secret.txt', 'B data'));

    TenantRun::as(STORAGE_TENANT_A, function () {
        $storage = app(TenantStorage::class);

        // The other tenant's folder name is only an ordinary folder inside A's own area.
        expect($storage->get('tenants/'.STORAGE_TENANT_B.'/secret.txt'))->toBeNull();
        $storage->put('tenants/'.STORAGE_TENANT_B.'/secret.txt', 'planted by A');
    });

    expect(file_get_contents(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_B.'/secret.txt')))->toBe('B data')
        ->and(file_exists(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_A.'/tenants/'.STORAGE_TENANT_B.'/secret.txt')))->toBeTrue();
})->group('tenant', 'sec');

it('throws when there is no tenant context', function (Closure $call) {
    $call(app(TenantStorage::class));
})->with([
    'put' => [fn (TenantStorage $s) => $s->put('a.txt', 'x')],
    'get' => [fn (TenantStorage $s) => $s->get('a.txt')],
    'exists' => [fn (TenantStorage $s) => $s->exists('a.txt')],
    'delete' => [fn (TenantStorage $s) => $s->delete('a.txt')],
    'files' => [fn (TenantStorage $s) => $s->files()],
    'putTemporary' => [fn (TenantStorage $s) => $s->putTemporary('a.txt', 'x')],
    'getTemporary' => [fn (TenantStorage $s) => $s->getTemporary('a.txt')],
    'purgeTemporary' => [fn (TenantStorage $s) => $s->purgeTemporary(0)],
    'filesOlderThan' => [fn (TenantStorage $s) => $s->filesOlderThan('', 0)],
    'deleteTemporary' => [fn (TenantStorage $s) => $s->deleteTemporary('a.txt')],
])->throws(TenantContextNotFoundException::class)->group('tenant', 'sec');

it('refuses a context whose tenant id is not a UUID', function (string $badId) {
    app()->instance('current_tenant_id', $badId);

    try {
        app(TenantStorage::class)->put('a.txt', 'x');
    } finally {
        app()->forgetInstance('current_tenant_id');
    }
})->with([
    'parent' => ['..'],
    'path' => ['../other'],
    'separator' => ['a/b'],
    'wildcard' => ['*'],
])->throws(InvalidArgumentException::class)->group('tenant', 'sec');

it('refuses every path that could leave the tenant folder, and writes nothing', function (string $path) {
    $before = ThrowawayDisk::tree();

    TenantRun::as(STORAGE_TENANT_A, function () use ($path) {
        $storage = app(TenantStorage::class);

        foreach ([
            fn () => $storage->put($path, 'x'),
            fn () => $storage->get($path),
            fn () => $storage->exists($path),
            fn () => $storage->delete($path),
            fn () => $storage->putTemporary($path, 'x'),
            fn () => $storage->deleteTemporary($path),
        ] as $attempt) {
            expect($attempt)->toThrow(InvalidArgumentException::class);
        }
    });

    expect(ThrowawayDisk::tree())->toBe($before);
})->with([
    'parent' => ['../x'],
    'deep parent' => ['a/../../b'],
    'only parent' => ['..'],
    'only dot' => ['.'],
    'current dir segment' => ['a/./b'],
    'absolute' => ['/etc/passwd'],
    'empty segment' => ['a//b'],
    'trailing slash' => ['a/b/'],
    'empty' => [''],
    'backslash' => ['a\\b'],
    'backslash parent' => ['..\\x'],
    'windows drive' => ['C:/x'],
    'nul byte' => ["a\0b"],
    'encoded parent' => ['%2e%2e/x'],
    'encoded slash' => ['a%2fb'],
    'home' => ['~/x'],
    'glob' => ['a*'],
    'space' => ['a b'],
    'newline' => ["a\nb"],
    'unicode dots' => ["\u{2025}/x"],
    'too long' => [implode('/', array_fill(0, 300, 'a'))],
    'segment too long' => [str_repeat('a', 129)],
])->group('tenant', 'sec');

it('refuses a link inside the tenant folder that points outside it', function () {
    TenantRun::as(STORAGE_TENANT_B, fn () => app(TenantStorage::class)->put('secret.txt', 'B data'));
    TenantRun::as(STORAGE_TENANT_A, fn () => app(TenantStorage::class)->put('own.txt', 'A data'));

    $link = ThrowawayDisk::path('tenants/'.STORAGE_TENANT_A.'/shortcut');

    if (! ThrowawayDisk::link(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_B), $link)) {
        if (getenv('CI')) {
            throw new RuntimeException('CI must be able to create symbolic links.');
        }

        Assert::markTestSkipped('This machine cannot create symbolic links (needs a privilege on Windows).');
    }

    TenantRun::as(STORAGE_TENANT_A, function () {
        $storage = app(TenantStorage::class);

        expect(fn () => $storage->get('shortcut/secret.txt'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $storage->exists('shortcut/secret.txt'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $storage->put('shortcut/planted.txt', 'x'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $storage->put('shortcut/new/deep.txt', 'x'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $storage->delete('shortcut/secret.txt'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $storage->files('shortcut'))->toThrow(InvalidArgumentException::class)
            ->and($storage->get('own.txt'))->toBe('A data');
    });

    expect(file_exists(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_B.'/secret.txt')))->toBeTrue()
        ->and(file_exists(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_B.'/planted.txt')))->toBeFalse();
})->group('tenant', 'sec');

it('refuses a link that points outside the whole disk', function () {
    $outside = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nexus-outside-'.bin2hex(random_bytes(6));
    mkdir($outside);
    file_put_contents($outside.DIRECTORY_SEPARATOR.'private.txt', 'outside');
    TenantRun::as(STORAGE_TENANT_A, fn () => app(TenantStorage::class)->put('own.txt', 'A data'));

    try {
        if (! ThrowawayDisk::link($outside, ThrowawayDisk::path('tenants/'.STORAGE_TENANT_A.'/out'))) {
            if (getenv('CI')) {
                throw new RuntimeException('CI must be able to create symbolic links.');
            }

            Assert::markTestSkipped('This machine cannot create symbolic links (needs a privilege on Windows).');
        }

        TenantRun::as(STORAGE_TENANT_A, function () {
            expect(fn () => app(TenantStorage::class)->get('out/private.txt'))->toThrow(InvalidArgumentException::class);
        });
    } finally {
        if (ThrowawayDisk::isLink(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_A.'/out'))) {
            ThrowawayDisk::removeLink(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_A.'/out'));
        }
        File::deleteDirectory($outside);
    }
})->group('tenant', 'sec');

it('keeps temporary files apart from normal files and purges only old ones of the current tenant', function () {
    TenantRun::as(STORAGE_TENANT_A, function () {
        $storage = app(TenantStorage::class);
        $storage->put('keep.txt', 'normal');
        $storage->putTemporary('old.tmp', 'old');
        $storage->putTemporary('fresh.tmp', 'fresh');

        // The reserved folder cannot be reached or listed through the normal methods.
        expect(fn () => $storage->put('_tmp/x.txt', 'x'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $storage->get('_tmp/old.tmp'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $storage->files('_tmp'))->toThrow(InvalidArgumentException::class)
            ->and($storage->files())->toBe(['keep.txt'])
            ->and($storage->getTemporary('old.tmp'))->toBe('old');
    });

    TenantRun::as(STORAGE_TENANT_B, fn () => app(TenantStorage::class)->putTemporary('old.tmp', 'B old'));

    touch(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_A.'/_tmp/old.tmp'), time() - 7200);
    touch(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_B.'/_tmp/old.tmp'), time() - 7200);

    TenantRun::as(STORAGE_TENANT_A, function () {
        $storage = app(TenantStorage::class);

        expect($storage->purgeTemporary(3600))->toBe(1)
            ->and($storage->getTemporary('old.tmp'))->toBeNull()
            ->and($storage->getTemporary('fresh.tmp'))->toBe('fresh')
            ->and($storage->get('keep.txt'))->toBe('normal');
        expect(fn () => $storage->purgeTemporary(-1))->toThrow(InvalidArgumentException::class);
    });

    TenantRun::as(STORAGE_TENANT_B, fn () => expect(app(TenantStorage::class)->getTemporary('old.tmp'))->toBe('B old'));
})->group('tenant', 'sec');

it('lists the files of a folder of the current tenant that are old enough', function () {
    TenantRun::as(STORAGE_TENANT_B, fn () => app(TenantStorage::class)->put('docs/b-old.txt', 'x'));

    TenantRun::as(STORAGE_TENANT_A, function () {
        $storage = app(TenantStorage::class);
        $storage->put('docs/old.txt', 'x');
        $storage->put('docs/fresh.txt', 'x');
        $storage->put('other/old.txt', 'x');

        foreach ([STORAGE_TENANT_A.'/docs/old.txt', STORAGE_TENANT_A.'/other/old.txt', STORAGE_TENANT_B.'/docs/b-old.txt'] as $file) {
            touch(Storage::disk(config('tenancy.storage_disk') ?: config('filesystems.default'))->path('tenants/'.$file), time() - 7200);
        }

        expect($storage->filesOlderThan('docs', 3600))->toBe(['docs/old.txt'])
            ->and($storage->filesOlderThan('docs', 0))->toBe(['docs/fresh.txt', 'docs/old.txt']);
        expect(fn () => $storage->filesOlderThan('docs', -1))->toThrow(InvalidArgumentException::class);
    });
})->group('tenant', 'sec');

it('deletes one temporary file of the current tenant, and only that one', function () {
    TenantRun::as(STORAGE_TENANT_A, function () {
        $storage = app(TenantStorage::class);
        $storage->put('keep.txt', 'normal');
        $storage->putTemporary('imports/one.csv', 'salaries');
        $storage->putTemporary('imports/two.csv', 'more');
    });
    TenantRun::as(STORAGE_TENANT_B, fn () => app(TenantStorage::class)->putTemporary('imports/one.csv', 'B salaries'));

    TenantRun::as(STORAGE_TENANT_A, function () {
        $storage = app(TenantStorage::class);

        expect($storage->deleteTemporary('imports/one.csv'))->toBeTrue()
            ->and($storage->getTemporary('imports/one.csv'))->toBeNull()
            ->and(file_exists(ThrowawayDisk::path('tenants/'.STORAGE_TENANT_A.'/_tmp/imports/one.csv')))->toBeFalse()
            // The other temporary file and the normal one are still there; a file that is gone is not deleted twice.
            ->and($storage->getTemporary('imports/two.csv'))->toBe('more')
            ->and($storage->get('keep.txt'))->toBe('normal')
            ->and($storage->deleteTemporary('imports/one.csv'))->toBeFalse()
            // A normal file is not a temporary one: the same name in the other area is not reached.
            ->and($storage->deleteTemporary('keep.txt'))->toBeFalse()
            ->and($storage->get('keep.txt'))->toBe('normal');
    });

    // The same name in another tenant's area was not touched.
    TenantRun::as(STORAGE_TENANT_B, fn () => expect(app(TenantStorage::class)->getTemporary('imports/one.csv'))->toBe('B salaries'));
})->group('tenant', 'sec');

it('keeps the shared area apart from every tenant', function () {
    $shared = app(GlobalStorage::class);
    $shared->put('templates/welcome.txt', 'hello');

    // No tenant context needed, and the file is under shared/, not under any tenant folder.
    expect($shared->get('templates/welcome.txt'))->toBe('hello')
        ->and(file_exists(ThrowawayDisk::path('shared/templates/welcome.txt')))->toBeTrue();

    TenantRun::as(STORAGE_TENANT_A, function () {
        $storage = app(TenantStorage::class);

        expect($storage->get('shared/templates/welcome.txt'))->toBeNull();
        $storage->put('shared/templates/welcome.txt', 'tenant copy');
    });

    expect($shared->get('templates/welcome.txt'))->toBe('hello')
        ->and($shared->exists('templates/welcome.txt'))->toBeTrue()
        ->and($shared->delete('templates/welcome.txt'))->toBeTrue()
        ->and($shared->exists('templates/welcome.txt'))->toBeFalse();
    expect(fn () => $shared->put('../tenants/x', 'x'))->toThrow(InvalidArgumentException::class);
})->group('tenant', 'sec');

it('does not carry the folder of one context into the next', function () {
    TenantRun::as(STORAGE_TENANT_A, fn () => app(TenantStorage::class)->put('k.txt', 'A'));

    expect(fn () => app(TenantStorage::class)->get('k.txt'))->toThrow(TenantContextNotFoundException::class);

    TenantRun::as(STORAGE_TENANT_B, fn () => expect(app(TenantStorage::class)->get('k.txt'))->toBeNull());
})->group('tenant', 'sec');
