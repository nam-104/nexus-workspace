<?php

use App\Shared\Contracts\DepartmentRegistry;
use App\Shared\Contracts\PositionRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P2-08, step 8.1: looking up departments and positions by code, and checking a whole set of them at once, for the
// import and the export of employees. HRM asks through these contracts and never reads the tables of Organization.

/**
 * A workspace with two departments and two positions, one of each deleted, and another workspace that uses the same codes.
 *
 * @return array{tenant: string, other: string, dept: array<string, string>, pos: array<string, string>, otherDept: string, otherPos: string}
 */
function registryWorld(): array
{
    $tenant = Fx::tenant();
    $other = Fx::tenant();
    $dept = ['ENG' => Fx::department($tenant, 'ENG'), 'OPS' => Fx::department($tenant, 'OPS'), 'OLD' => Fx::department($tenant, 'OLD')];
    $pos = ['DEV' => Fx::position($tenant, 'DEV'), 'QA' => Fx::position($tenant, 'QA'), 'OLD' => Fx::position($tenant, 'OLD')];
    Fx::db()->table('departments')->where('id', $dept['OLD'])->update(['deleted_at' => now()]);
    Fx::db()->table('positions')->where('id', $pos['OLD'])->update(['deleted_at' => now()]);

    return ['tenant' => $tenant, 'other' => $other, 'dept' => $dept, 'pos' => $pos, 'otherDept' => Fx::department($other, 'ENG'), 'otherPos' => Fx::position($other, 'DEV')];
}

/** @return list<string> the queries run by the callback */
function registryQueries(Closure $callback): array
{
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $callback();

    return $queries;
}

it('finds the live departments and positions of the workspace by code, as code => id', function () {
    $w = registryWorld();

    $found = TenantRun::as($w['tenant'], fn () => [
        app(DepartmentRegistry::class)->idsByCodes(['ENG', 'OPS', 'OLD', 'NOPE', 'ENG']),
        app(PositionRegistry::class)->idsByCodes(['DEV', 'QA', 'OLD', 'NOPE', 'DEV']),
    ]);

    // A removed one, a code nobody has and another workspace's are not in the answer; a code asked twice is answered once.
    expect($found[0])->toBe(['ENG' => $w['dept']['ENG'], 'OPS' => $w['dept']['OPS']])
        ->and($found[1])->toBe(['DEV' => $w['pos']['DEV'], 'QA' => $w['pos']['QA']])
        ->and($found[0]['ENG'])->not->toBe($w['otherDept'])
        ->and($found[1]['DEV'])->not->toBe($w['otherPos']);
})->group('auth', 'tenant');

it('finds the codes of departments and positions by id, as id => code, and nothing of another workspace', function () {
    $w = registryWorld();
    $missing = (string) Str::uuid();

    $found = TenantRun::as($w['tenant'], fn () => [
        app(DepartmentRegistry::class)->codesByIds([$w['dept']['ENG'], $w['dept']['OLD'], $w['otherDept'], $missing]),
        app(PositionRegistry::class)->codesByIds([$w['pos']['QA'], $w['pos']['OLD'], $w['otherPos'], $missing]),
    ]);

    expect($found[0])->toBe([$w['dept']['ENG'] => 'ENG'])->and($found[1])->toBe([$w['pos']['QA'] => 'QA']);
})->group('auth', 'tenant', 'sec');

it('answers nothing for nothing, without asking the database', function () {
    $w = registryWorld();

    $queries = registryQueries(fn () => TenantRun::as($w['tenant'], function () {
        expect(app(DepartmentRegistry::class)->idsByCodes([]))->toBe([])
            ->and(app(DepartmentRegistry::class)->codesByIds([]))->toBe([])
            ->and(app(PositionRegistry::class)->idsByCodes([]))->toBe([])
            ->and(app(PositionRegistry::class)->codesByIds([]))->toBe([]);
    }));

    expect(array_filter($queries, fn (string $sql) => str_contains($sql, '"departments"') || str_contains($sql, '"positions"')))->toBe([]);
})->group('auth', 'tenant');

it('asks in chunks, not once for every code: a few queries for thousands of codes', function () {
    $w = registryWorld();
    $codes = array_map(fn (int $n) => "C{$n}", range(1, 2500));
    $codes[] = 'ENG';

    $queries = registryQueries(fn () => TenantRun::as($w['tenant'], function () use ($codes, $w) {
        expect(app(DepartmentRegistry::class)->idsByCodes($codes))->toBe(['ENG' => $w['dept']['ENG']]);
    }));

    $onDepartments = array_filter($queries, fn (string $sql) => str_contains($sql, 'from "departments"'));
    // 2501 distinct codes at 1000 a chunk is 3 queries.
    expect(count($onDepartments))->toBe(3);
})->group('auth', 'tenant');

it('says which of a set of departments are still live, under the one lock of the department tree, taken once', function () {
    $w = registryWorld();
    $set = [$w['dept']['ENG'], $w['dept']['OLD'], $w['otherDept'], (string) Str::uuid(), $w['dept']['OPS']];

    $queries = registryQueries(fn () => TenantRun::as($w['tenant'], function () use ($set, $w) {
        $live = DB::transaction(fn () => app(DepartmentRegistry::class)->liveIdsUnderLock($set));
        expect($live)->toEqualCanonicalizing([$w['dept']['ENG'], $w['dept']['OPS']]);
    }));

    expect(count(array_filter($queries, fn (string $sql) => str_contains($sql, 'pg_advisory_xact_lock'))))->toBe(1);
})->group('auth', 'tenant');

it('waits for a department being deleted, and for a position being deleted, before it says what is live', function () {
    $w = registryWorld();
    config()->set('database.connections.registry_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('registry_holder');
    $waited = function (Closure $call): bool {
        try {
            $call();
        } catch (QueryException $e) {
            return $e->getCode() === '55P03';
        }

        return false;
    };

    $holder->beginTransaction();

    try {
        // The tree of departments is locked (what every change of the structure takes first) and a position row is locked for update.
        $holder->select("select pg_advisory_xact_lock(hashtext('departments:' || ?))", [$w['tenant']]);
        $holder->select('select id from positions where id = ? for update', [$w['pos']['DEV']]);
        DB::statement("set lock_timeout = '300ms'");

        expect($waited(fn () => TenantRun::as($w['tenant'], fn () => DB::transaction(fn () => app(DepartmentRegistry::class)->liveIdsUnderLock([$w['dept']['ENG']])))))->toBeTrue()
            ->and($waited(fn () => TenantRun::as($w['tenant'], fn () => DB::transaction(fn () => app(PositionRegistry::class)->liveIdsUnderLock([$w['pos']['DEV']])))))->toBeTrue()
            // Another position, and the positions of another workspace, are not in the way.
            ->and($waited(fn () => TenantRun::as($w['tenant'], fn () => DB::transaction(fn () => app(PositionRegistry::class)->liveIdsUnderLock([$w['pos']['QA']])))))->toBeFalse();
    } finally {
        DB::statement('set lock_timeout = 0');
        $holder->rollBack();
        DB::purge('registry_holder');
    }

    expect(TenantRun::as($w['tenant'], fn () => DB::transaction(fn () => app(PositionRegistry::class)->liveIdsUnderLock([$w['pos']['DEV'], $w['pos']['OLD'], $w['otherPos']]))))->toBe([$w['pos']['DEV']]);
})->group('auth', 'tenant', 'sec');

it('locks a set of positions for share in the order of their ids, whatever order it was given in', function () {
    $w = registryWorld();
    $ids = [$w['pos']['QA'], $w['pos']['DEV']];
    sort($ids);

    $queries = registryQueries(fn () => TenantRun::as($w['tenant'], function () use ($w) {
        DB::transaction(fn () => app(PositionRegistry::class)->liveIdsUnderLock([$w['pos']['QA'], $w['pos']['DEV'], $w['pos']['QA']]));
    }));

    $locks = array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'for share')));
    expect($locks)->toHaveCount(1)->and($locks[0])->toContain('order by "id"');
    expect(TenantRun::as($w['tenant'], fn () => DB::transaction(fn () => app(PositionRegistry::class)->liveIdsUnderLock([$w['pos']['QA'], $w['pos']['DEV']]))))->toBe($ids);
})->group('auth', 'tenant');
