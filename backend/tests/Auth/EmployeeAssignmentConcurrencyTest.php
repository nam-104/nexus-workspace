<?php

use App\Modules\Organization\Application\Positions\ManagePositions;
use App\Modules\Organization\Infrastructure\Persistence\Models\Position;
use App\Shared\Contracts\DepartmentRegistry;
use App\Shared\Contracts\PositionRegistry;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P2-03, step 3: giving an employee a department or a position must not race with deleting it. As in
// DepartmentConcurrencyTest, a real race is not repeatable, so the other side is held on a second connection and the
// code under test is expected to wait for it; with a short lock_timeout waiting is SQLSTATE 55P03.

/**
 * Runs the callback while a second connection holds a lock taken by the given statement, and puts everything back in a
 * finally. The callback receives a function that commits the second connection and that connection itself (what the
 * holder writes is written by the other request, so it never waits for its own lock).
 *
 * @param  list<mixed>  $bindings
 * @param  Closure(Closure(): void, ConnectionInterface): void  $callback
 */
function withHeldLock(string $statement, array $bindings, Closure $callback): void
{
    config()->set('database.connections.lock_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('lock_holder');
    $holder->beginTransaction();
    $released = false;

    try {
        $holder->select($statement, $bindings);
        DB::statement("set lock_timeout = '300ms'");

        $callback(function () use ($holder, &$released): void {
            $holder->commit();
            $released = true;
        }, $holder);
    } finally {
        DB::statement('set lock_timeout = 0');
        if (! $released && $holder->transactionLevel() > 0) {
            $holder->rollBack();
        }
        DB::purge('lock_holder');
    }
}

function waitedOnLock(Closure $callback): bool
{
    try {
        $callback();
    } catch (QueryException $e) {
        return $e->getCode() === '55P03';
    }

    return false;
}

it('makes a department check wait for the workspace lock of the tree', function () {
    $tenant = Fx::tenant();
    $department = Fx::department($tenant, 'ENG');

    withHeldLock("select pg_advisory_xact_lock(hashtext('departments:' || ?))", [$tenant], function (Closure $release) use ($tenant, $department) {
        $check = fn () => TenantRun::as($tenant, fn () => app(DepartmentRegistry::class)->isLiveUnderLock($department));

        expect(waitedOnLock($check))->toBeTrue();

        $release();

        expect($check())->toBeTrue();
    });
})->group('auth', 'tenant', 'sec');

it('does not make a department check wait for the lock of another workspace', function () {
    $tenant = Fx::tenant();
    $department = Fx::department($tenant, 'ENG');

    withHeldLock("select pg_advisory_xact_lock(hashtext('departments:' || ?))", [Fx::tenant()], function () use ($tenant, $department) {
        expect(TenantRun::as($tenant, fn () => app(DepartmentRegistry::class)->isLiveUnderLock($department)))->toBeTrue();
    });
})->group('auth', 'tenant', 'sec');

it('makes a position check wait while that position is being deleted, then see it gone', function () {
    $tenant = Fx::tenant();
    $position = Fx::position($tenant, 'DEV');

    withHeldLock('select id from positions where id = ? for update', [$position], function (Closure $release, ConnectionInterface $holder) use ($tenant, $position) {
        $check = fn () => TenantRun::as($tenant, fn () => app(PositionRegistry::class)->isLiveUnderLock($position));

        expect(waitedOnLock($check))->toBeTrue();

        $holder->table('positions')->where('id', $position)->update(['deleted_at' => now()]);
        $release();

        expect($check())->toBeFalse();
    });
})->group('auth', 'tenant', 'sec');

it('makes the delete of a position wait while somebody is being given it', function () {
    $tenant = Fx::tenant();
    $position = Fx::position($tenant, 'DEV');

    withHeldLock('select id from positions where id = ? for share', [$position], function (Closure $release) use ($tenant, $position) {
        $delete = fn () => TenantRun::as($tenant, fn () => app(ManagePositions::class)->delete(Position::query()->findOrFail($position)));

        // The delete has to queue before it counts who holds the position: counted first and deleted after the wait, it
        // would delete a position that the other request has just given away.
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        expect(waitedOnLock($delete))->toBeTrue()
            ->and(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "employees"')))->toBe([])
            ->and(Fx::db()->table('positions')->where('id', $position)->value('deleted_at'))->toBeNull();

        // The person who was being given it commits their employee; the delete that follows sees them.
        Fx::employee($tenant, 'E-new', null, $position);
        $release();

        expect($delete)->toThrow(BusinessException::class, 'still hold this position');
    });
})->group('auth', 'tenant', 'sec');

it('does nothing when the position was deleted by someone else in the meantime', function () {
    $tenant = Fx::tenant();
    $position = Fx::position($tenant, 'DEV');
    $stale = TenantRun::as($tenant, fn () => Position::query()->findOrFail($position));

    Fx::db()->table('positions')->where('id', $position)->update(['deleted_at' => now()]);
    TenantRun::as($tenant, fn () => app(ManagePositions::class)->delete($stale));

    expect(Fx::db()->table('audit_logs')->where('action', 'position.deleted')->where('resource_id', $position)->exists())->toBeFalse();
})->group('auth', 'tenant', 'sec');
