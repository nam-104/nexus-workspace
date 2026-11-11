<?php

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Contracts\DepartmentTree;
use App\Shared\Contracts\EmployeePlacement;
use App\Shared\Contracts\MemberEmployee;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-11, step 11.1: the three things the data scope needs to know about a person and the organisation: which
// employee they are, which department that employee sits in, and which departments are below a department.

/**
 * A tenant with a tree: HQ > (Sales > (North > Field), Support).
 *
 * @return array{tenant: string, hq: string, sales: string, north: string, field: string, support: string}
 */
function scopeTree(): array
{
    $tenant = Fx::tenant();
    $hq = Fx::department($tenant, 'HQ');
    $sales = Fx::department($tenant, 'SALES', $hq);
    $north = Fx::department($tenant, 'NORTH', $sales);
    $field = Fx::department($tenant, 'FIELD', $north);
    $support = Fx::department($tenant, 'SUPPORT', $hq);

    return compact('tenant', 'hq', 'sales', 'north', 'field', 'support');
}

/**
 * The department codes below (and including) a department, found the way a list endpoint will find them.
 *
 * @return list<string>
 */
function scopeSubtreeCodes(string $tenant, string $root): array
{
    return TenantRun::as($tenant, function () use ($root) {
        $query = Department::query();
        app(DepartmentTree::class)->whereInSubtree($query, 'departments.id', $root);

        return array_values(array_map('strval', $query->orderBy('code')->pluck('code')->all()));
    });
}

it('gives the employee of an active member, and nothing for anyone else', function (string $status, bool $deleted, bool $linked, bool $found) {
    $tenant = Fx::tenant();
    $employee = Fx::employee($tenant);
    $user = Fx::user();
    Fx::membership($tenant, $user, $status, $linked ? $employee : null, $deleted);

    $answer = TenantRun::as($tenant, fn () => app(MemberEmployee::class)->employeeIdOf($tenant, $user));

    expect($answer)->toBe($found ? $employee : null);
})->with([
    'active, linked' => ['ACTIVE', false, true, true],
    'active, not linked to an employee' => ['ACTIVE', false, false, false],
    'invited' => ['INVITED', false, true, false],
    'suspended' => ['SUSPENDED', false, true, false],
    'soft-deleted' => ['ACTIVE', true, true, false],
])->group('scope', 'tenant');

it('does not give the employee of a membership in another workspace', function () {
    $mine = Fx::tenant();
    $theirs = Fx::tenant();
    $user = Fx::user();
    Fx::membership($theirs, $user, 'ACTIVE', Fx::employee($theirs));

    expect(TenantRun::as($mine, fn () => app(MemberEmployee::class)->employeeIdOf($mine, $user)))->toBeNull()
        ->and(TenantRun::as($mine, fn () => app(MemberEmployee::class)->employeeIdOf($theirs, $user)))->toBeNull();
})->group('scope', 'tenant', 'rls');

it('gives the department of an employee, and null when there is none to give', function () {
    $tree = scopeTree();
    $tenant = $tree['tenant'];
    $placed = Fx::employee($tenant, 'E-1', $tree['north']);
    $loose = Fx::employee($tenant, 'E-2');
    $gone = Fx::employee($tenant, 'E-3', $tree['north']);
    Fx::db()->table('employees')->where('id', $gone)->update(['deleted_at' => now()]);

    $placement = fn (string $id) => TenantRun::as($tenant, fn () => app(EmployeePlacement::class)->departmentIdOf($id));

    expect($placement($placed))->toBe($tree['north'])
        ->and($placement($loose))->toBeNull()
        ->and($placement($gone))->toBeNull()
        ->and($placement((string) Str::uuid()))->toBeNull();
})->group('scope');

it('does not give the department of an employee of another workspace', function () {
    $theirs = scopeTree();
    $employee = Fx::employee($theirs['tenant'], 'E-1', $theirs['north']);

    expect(TenantRun::as(Fx::tenant(), fn () => app(EmployeePlacement::class)->departmentIdOf($employee)))->toBeNull();
})->group('scope', 'rls');

it('finds a department and everything below it, at any depth, and nothing beside or above', function (string $root, array $codes) {
    $tree = scopeTree();

    expect(scopeSubtreeCodes($tree['tenant'], $tree[$root]))->toBe($codes);
})->with([
    'the top' => ['hq', ['FIELD', 'HQ', 'NORTH', 'SALES', 'SUPPORT']],
    'a branch' => ['sales', ['FIELD', 'NORTH', 'SALES']],
    'a middle level' => ['north', ['FIELD', 'NORTH']],
    'a leaf' => ['field', ['FIELD']],
    'a sibling leaf' => ['support', ['SUPPORT']],
])->group('scope');

it('leaves out a soft-deleted department and everything reachable only through it', function () {
    $tree = scopeTree();
    Fx::db()->table('departments')->where('id', $tree['north'])->update(['deleted_at' => now()]);

    expect(scopeSubtreeCodes($tree['tenant'], $tree['hq']))->toBe(['HQ', 'SALES', 'SUPPORT'])
        ->and(scopeSubtreeCodes($tree['tenant'], $tree['north']))->toBe([])
        ->and(scopeSubtreeCodes($tree['tenant'], $tree['field']))->toBe(['FIELD']);
})->group('scope');

it('ends by itself when departments are each other\'s parents', function () {
    $tree = scopeTree();
    // The schema lets a department point at one of its own descendants; the walk must still stop.
    Fx::db()->table('departments')->where('id', $tree['sales'])->update(['parent_id' => $tree['field']]);

    expect(scopeSubtreeCodes($tree['tenant'], $tree['sales']))->toBe(['FIELD', 'NORTH', 'SALES']);
})->group('scope');

it('keeps nothing for an unknown department, a department of another workspace, or no workspace at all', function () {
    $mine = scopeTree();
    $theirs = scopeTree();

    expect(scopeSubtreeCodes($mine['tenant'], (string) Str::uuid()))->toBe([])
        ->and(scopeSubtreeCodes($mine['tenant'], $theirs['hq']))->toBe([]);

    // Outside a workspace the filter does not even ask the database for the tree.
    $none = DB::table('departments');
    app(DepartmentTree::class)->whereInSubtree($none, 'id', $mine['hq']);
    expect($none->toSql())->toContain('false')
        ->and($none->toSql())->not->toContain('recursive')
        ->and($none->count())->toBe(0);
})->group('scope', 'rls');

it('restricts any table that has a department column, in one statement however deep the tree is', function () {
    $tree = scopeTree();
    $tenant = $tree['tenant'];
    foreach (['hq' => 2, 'sales' => 3, 'north' => 1, 'field' => 4, 'support' => 1] as $department => $people) {
        foreach (range(1, $people) as $i) {
            Fx::employee($tenant, "{$department}-{$i}", $tree[$department]);
        }
    }
    Fx::employee($tenant, 'loose');

    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });

    $count = fn (string $root) => TenantRun::as($tenant, function () use ($tree, $root) {
        $query = Employee::query();
        app(DepartmentTree::class)->whereInSubtree($query, 'employees.department_id', $tree[$root]);

        return $query->count();
    });
    $before = count($log);

    expect($count('hq'))->toBe(11)         // everyone with a department, not "loose"
        ->and($count('sales'))->toBe(8)    // sales 3 + north 1 + field 4
        ->and($count('north'))->toBe(5)
        ->and($count('support'))->toBe(1);

    $counting = array_slice($log, $before);
    // Four counts, one statement each (plus the statements that open and close the tenant context, which have no CTE).
    expect(count(array_filter($counting, fn (string $sql) => str_contains($sql, 'with recursive'))))->toBe(4);
})->group('scope');

it('lists the ids of a subtree in one statement, the same set as the filter finds', function () {
    $tree = scopeTree();
    $ids = fn (string $root) => TenantRun::as($tree['tenant'], function () use ($root) {
        $ids = app(DepartmentTree::class)->subtreeIds($root);
        sort($ids);

        return $ids;
    });
    $sorted = function (string ...$departments) use ($tree) {
        $ids = array_map(fn (string $name) => $tree[$name], $departments);
        sort($ids);

        return $ids;
    };

    expect($ids($tree['sales']))->toBe($sorted('sales', 'north', 'field'))
        ->and($ids($tree['support']))->toBe($sorted('support'))
        ->and($ids((string) Str::uuid()))->toBe([])
        ->and(app(DepartmentTree::class)->subtreeIds($tree['sales']))->toBe([]);

    Fx::db()->table('departments')->where('id', $tree['north'])->update(['deleted_at' => now()]);
    expect($ids($tree['sales']))->toBe($sorted('sales'));

    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $ids($tree['hq']);
    expect(count(array_filter($log, fn (string $sql) => str_contains($sql, 'with recursive'))))->toBe(1);
})->group('scope');
