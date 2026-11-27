<?php

use App\Modules\Organization\Application\Departments\ManageDepartments;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-01: every change of the department structure takes the advisory lock of the workspace first, so two requests
// cannot each see a tree that is fine and together make a cycle. A real race is not repeatable, so the lock is held on a
// second connection, and the use cases are expected to wait for it: with a short lock_timeout, waiting is an error
// (SQLSTATE 55P03) and not waiting is a normal answer.

/**
 * Holds the department lock of the tenant on a connection of its own until the callback is done, and puts everything
 * back in a finally, so a test that fails half-way leaves no lock and no setting behind.
 *
 * @param  Closure(Closure(): void): void  $callback  receives a function that commits the other connection (releases the lock)
 */
function withDepartmentLockHeld(string $tenant, Closure $callback): void
{
    config()->set('database.connections.lock_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('lock_holder');
    $holder->beginTransaction();
    $released = false;

    try {
        $holder->select("select pg_advisory_xact_lock(hashtext('departments:' || ?))", [$tenant]);
        DB::statement("set lock_timeout = '300ms'");

        $callback(function () use ($holder, &$released): void {
            $holder->commit();
            $released = true;
        });
    } finally {
        DB::statement('set lock_timeout = 0');
        if (! $released && $holder->transactionLevel() > 0) {
            $holder->rollBack();
        }
        DB::purge('lock_holder');
    }
}

/**
 * The SQLSTATE of the database error the callback raises, or null when it raises none.
 */
function sqlStateOf(Closure $callback): ?string
{
    try {
        $callback();
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

it('makes create, move and delete wait for the workspace lock, and lets rename pass', function () {
    $world = ScopeFixtures::world();
    $d = $world['dept'];
    $empty = Fx::department($world['tenant'], 'EMPTY', $d['HQ']);
    $manage = fn (Closure $use) => fn () => TenantRun::as($world['tenant'], fn () => $use(app(ManageDepartments::class)));

    withDepartmentLockHeld($world['tenant'], function (Closure $release) use ($manage, $d, $empty) {
        expect(sqlStateOf($manage(fn (ManageDepartments $m) => $m->create('New', 'NEW', $d['SALES']))))->toBe('55P03')
            ->and(sqlStateOf($manage(fn (ManageDepartments $m) => $m->move(Department::withoutGlobalScopes()->findOrFail($d['SUPPORT']), $d['SALES']))))->toBe('55P03')
            ->and(sqlStateOf($manage(fn (ManageDepartments $m) => $m->delete(Department::withoutGlobalScopes()->findOrFail($empty)))))->toBe('55P03');

        // Renaming changes no structure, so it does not queue behind the lock.
        $renamed = $manage(fn (ManageDepartments $m) => $m->rename(Department::withoutGlobalScopes()->findOrFail($d['SUPPORT']), 'Care', null));
        expect(sqlStateOf($renamed))->toBeNull();

        // Nothing of the refused calls was written.
        expect(Fx::db()->table('departments')->where('code', 'NEW')->exists())->toBeFalse()
            ->and(Fx::db()->table('departments')->where('id', $d['SUPPORT'])->value('parent_id'))->toBe($d['HQ'])
            ->and(Fx::db()->table('departments')->where('id', $empty)->value('deleted_at'))->toBeNull();

        $release();

        expect(sqlStateOf($manage(fn (ManageDepartments $m) => $m->move(Department::withoutGlobalScopes()->findOrFail($d['SUPPORT']), $d['SALES']))))->toBeNull();
    });

    expect(Fx::db()->table('departments')->where('id', $d['SUPPORT'])->value('parent_id'))->toBe($d['SALES']);
})->group('auth', 'tenant', 'sec');

it('does not wait for the lock of another workspace', function () {
    $world = ScopeFixtures::world();
    $other = Fx::tenant();
    $theirs = Fx::department($other, 'THEIRS');

    withDepartmentLockHeld($other, function () use ($world) {
        $created = fn () => TenantRun::as($world['tenant'], fn () => app(ManageDepartments::class)->create('New', 'NEW', $world['dept']['SALES']));

        expect(sqlStateOf($created))->toBeNull();
    });

    expect(Fx::db()->table('departments')->where('id', $theirs)->value('deleted_at'))->toBeNull();
})->group('auth', 'tenant', 'sec');

it('refuses A under B and B under A one after the other', function () {
    $world = ScopeFixtures::world();
    $a = Fx::department($world['tenant'], 'A', $world['dept']['HQ']);
    $b = Fx::department($world['tenant'], 'B', $world['dept']['HQ']);
    $move = fn (string $node, string $parent) => TenantRun::as($world['tenant'], fn () => app(ManageDepartments::class)->move(Department::query()->findOrFail($node), $parent));

    $move($a, $b);

    expect(fn () => $move($b, $a))->toThrow(BusinessException::class, 'cannot be moved under itself');
    expect(Fx::db()->table('departments')->where('id', $a)->value('parent_id'))->toBe($b)
        ->and(Fx::db()->table('departments')->where('id', $b)->value('parent_id'))->toBe($world['dept']['HQ']);
})->group('auth', 'tenant', 'sec');
