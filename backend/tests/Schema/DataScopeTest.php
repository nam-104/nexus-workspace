<?php

use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Exceptions\UnsupportedDataScopeException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-11, step 11.2: DataScopeFilter narrows a query by the scope of a permission, and answers for one record at a
// time; the two must agree. Expectations of the hand-written cases are typed in, not computed from the code.

/**
 * A tenant with the departments HQ > (SALES > (NORTH > FIELD), SUPPORT) and an employee in each, two in SALES, and one
 * without a department.
 *
 * @return array{tenant: string, dept: array<string, string>, emp: array<string, string>}
 */
function scopeWorld(): array
{
    $tenant = Fx::tenant();
    $dept = ['HQ' => Fx::department($tenant, 'HQ')];
    $dept['SALES'] = Fx::department($tenant, 'SALES', $dept['HQ']);
    $dept['NORTH'] = Fx::department($tenant, 'NORTH', $dept['SALES']);
    $dept['FIELD'] = Fx::department($tenant, 'FIELD', $dept['NORTH']);
    $dept['SUPPORT'] = Fx::department($tenant, 'SUPPORT', $dept['HQ']);

    $emp = [];
    foreach (['E-hq' => 'HQ', 'E-sales1' => 'SALES', 'E-sales2' => 'SALES', 'E-north' => 'NORTH', 'E-field' => 'FIELD', 'E-support' => 'SUPPORT', 'E-loose' => null] as $code => $in) {
        $emp[$code] = Fx::employee($tenant, $code, $in === null ? null : $dept[$in]);
    }

    return ['tenant' => $tenant, 'dept' => $dept, 'emp' => $emp];
}

/**
 * A person of the tenant, linked to an employee (or not), holding the given scope on the two "view" permissions (or
 * nothing).
 *
 * @param  array<string, string>  $grants  permission => scope
 */
function scopePerson(string $tenant, ?string $employee, array $grants): User
{
    $user = User::factory()->create();
    Fx::membership($tenant, (string) $user->id, 'ACTIVE', $employee);
    if ($grants !== []) {
        $role = Fx::role($tenant, 'scope_'.substr(md5((string) $user->id), 0, 8));
        foreach ($grants as $permission => $scope) {
            Fx::db()->table('role_permissions')->insert([
                'tenant_id' => $tenant, 'role_id' => $role, 'data_scope' => $scope,
                'permission_id' => Fx::db()->table('permissions')->where('action', $permission)->value('id'),
            ]);
        }
        Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role_id' => $role]);
    }

    return $user;
}

/**
 * @param  array<string, string>|string  $scope
 * @return array<string, string>
 */
function scopeViewGrants(array|string $scope): array
{
    return is_array($scope) ? $scope : ['employee.view' => $scope, 'department.view' => $scope];
}

function scopeRequest(?object $caller): Request
{
    $request = Request::create('/');
    $request->setUserResolver(fn () => $caller);

    return $request;
}

/**
 * The codes of the employees ("employees") or departments ("departments") a request reaches, by the filtered query and
 * by asking about every record, one by one. Both must be the same list.
 *
 * @return array{query: list<string>, records: list<string>}
 */
function scopeReached(string $tenant, Request $request, string $resource): array
{
    $permission = $resource === 'employees' ? 'employee.view' : 'department.view';
    $column = $resource === 'employees' ? 'employee_code' : 'code';

    return TenantRun::as($tenant, function () use ($request, $resource, $permission, $column) {
        $filter = app(DataScopeFilter::class);
        $query = $resource === 'employees' ? Employee::query() : Department::query();
        $filter->apply($query, $request, $permission, $resource === 'employees' ? ScopeColumns::employees() : ScopeColumns::departments());

        $everything = $resource === 'employees' ? Employee::query()->get() : Department::query()->get();
        $covered = $everything->filter(fn ($record) => $filter->covers($request, $permission, $record));

        return [
            'query' => array_values(array_map('strval', $query->orderBy($column)->pluck($column)->all())),
            'records' => array_values(array_map('strval', $covered->pluck($column)->sort()->values()->all())),
        ];
    });
}

it('reaches the rows the scope allows, for lists and for single records alike', function (?string $own, string|array|null $grant, array $employees, array $departments) {
    $world = scopeWorld();
    $person = scopePerson($world['tenant'], $own === null ? null : $world['emp'][$own], $grant === null ? [] : scopeViewGrants($grant));
    $request = scopeRequest($person);

    $employeesReached = scopeReached($world['tenant'], $request, 'employees');
    $departmentsReached = scopeReached($world['tenant'], $request, 'departments');

    expect($employeesReached['query'])->toBe($employees)
        ->and($employeesReached['records'])->toBe($employees)
        ->and($departmentsReached['query'])->toBe($departments)
        ->and($departmentsReached['records'])->toBe($departments);
})->with([
    'TENANT, whoever they are' => ['E-loose', 'TENANT', ['E-field', 'E-hq', 'E-loose', 'E-north', 'E-sales1', 'E-sales2', 'E-support'], ['FIELD', 'HQ', 'NORTH', 'SALES', 'SUPPORT']],
    'TENANT without an employee' => [null, 'TENANT', ['E-field', 'E-hq', 'E-loose', 'E-north', 'E-sales1', 'E-sales2', 'E-support'], ['FIELD', 'HQ', 'NORTH', 'SALES', 'SUPPORT']],
    'DEPARTMENT in a middle level' => ['E-north', 'DEPARTMENT', ['E-field', 'E-north'], ['FIELD', 'NORTH']],
    'DEPARTMENT in a branch (a colleague too)' => ['E-sales1', 'DEPARTMENT', ['E-field', 'E-north', 'E-sales1', 'E-sales2'], ['FIELD', 'NORTH', 'SALES']],
    'DEPARTMENT at the top: all but the one without a department' => ['E-hq', 'DEPARTMENT', ['E-field', 'E-hq', 'E-north', 'E-sales1', 'E-sales2', 'E-support'], ['FIELD', 'HQ', 'NORTH', 'SALES', 'SUPPORT']],
    'DEPARTMENT in a leaf' => ['E-support', 'DEPARTMENT', ['E-support'], ['SUPPORT']],
    'DEPARTMENT without a department' => ['E-loose', 'DEPARTMENT', [], []],
    'DEPARTMENT without an employee' => [null, 'DEPARTMENT', [], []],
    'OWN: the row of the employee; the department of the employee' => ['E-north', 'OWN', ['E-north'], ['NORTH']],
    'OWN without a department: the row only' => ['E-loose', 'OWN', ['E-loose'], []],
    'OWN without an employee' => [null, 'OWN', [], []],
    'each permission has its own scope: employees by TENANT, departments by OWN' => ['E-north', ['employee.view' => 'TENANT', 'department.view' => 'OWN'], ['E-field', 'E-hq', 'E-loose', 'E-north', 'E-sales1', 'E-sales2', 'E-support'], ['NORTH']],
    'nothing granted' => ['E-hq', null, [], []],
    'the other permissions of the module do not count' => ['E-hq', ['employee.update' => 'TENANT', 'department.update' => 'TENANT'], [], []],
])->group('scope', 'rbac');

it('gives the narrowest to the widest of several roles, and never less than the narrowest alone', function () {
    $world = scopeWorld();
    $person = scopePerson($world['tenant'], $world['emp']['E-north'], ['employee.view' => 'OWN']);
    $second = Fx::role($world['tenant'], 'wide');
    Fx::db()->table('role_permissions')->insert(['tenant_id' => $world['tenant'], 'role_id' => $second, 'data_scope' => 'DEPARTMENT', 'permission_id' => Fx::db()->table('permissions')->where('action', 'employee.view')->value('id')]);

    expect(scopeReached($world['tenant'], scopeRequest($person), 'employees')['query'])->toBe(['E-north']);

    Fx::db()->table('user_roles')->insert(['tenant_id' => $world['tenant'], 'user_id' => $person->id, 'role_id' => $second]);
    // The role was given past the application (set-up), so the permission cache is told by hand, as the API's events do.
    app(PermissionCacheVersion::class)->bumpGlobal();

    expect(scopeReached($world['tenant'], scopeRequest($person), 'employees'))->toBe(['query' => ['E-field', 'E-north'], 'records' => ['E-field', 'E-north']]);
})->group('scope', 'rbac');

it('matches a naive walk of the tree in memory on random trees, for lists and for single records', function (int $seed) {
    mt_srand($seed);
    $tenant = Fx::tenant();

    $departments = [];
    foreach (range(0, 11) as $i) {
        $parent = $i === 0 || mt_rand(1, 5) === 1 ? null : mt_rand(0, $i - 1);
        $id = Fx::department($tenant, "D{$i}", $parent === null ? null : $departments[$parent]['id'] ?? null);
        $departments[$i] = ['id' => $id, 'parent' => $parent, 'deleted' => false];
    }
    foreach ($departments as $i => $department) {
        if (mt_rand(1, 6) === 1) {
            $departments[$i]['deleted'] = true;
            Fx::db()->table('departments')->where('id', $department['id'])->update(['deleted_at' => now()]);
        }
    }

    $employees = [];
    foreach (range(0, 15) as $i) {
        $in = mt_rand(1, 5) === 1 ? null : mt_rand(0, 11);
        $employees[$i] = ['id' => Fx::employee($tenant, sprintf('E%02d', $i), $in === null ? null : $departments[$in]['id']), 'department' => $in, 'deleted' => mt_rand(1, 8) === 1];
        if ($employees[$i]['deleted']) {
            Fx::db()->table('employees')->where('id', $employees[$i]['id'])->update(['deleted_at' => now()]);
        }
    }

    // The naive answer: walk down from a department through departments that are not deleted.
    $below = function (?int $root) use ($departments): array {
        if ($root === null || $departments[$root]['deleted']) {
            return [];
        }
        $found = [$root];
        for ($next = 0; $next < count($found); $next++) {
            foreach ($departments as $i => $department) {
                if ($department['parent'] === $found[$next] && ! $department['deleted'] && ! in_array($i, $found, true)) {
                    $found[] = $i;
                }
            }
        }

        return $found;
    };
    $liveEmployees = array_keys(array_filter($employees, fn ($employee) => ! $employee['deleted']));
    $liveDepartments = array_keys(array_filter($departments, fn ($department) => ! $department['deleted']));
    $codesOf = fn (array $indexes, string $prefix) => collect($indexes)->map(fn (int $i) => $prefix === 'E' ? sprintf('E%02d', $i) : "D{$i}")->sort()->values()->all();

    foreach (['OWN', 'DEPARTMENT', 'TENANT'] as $scope) {
        foreach ([mt_rand(0, 15), mt_rand(0, 15), mt_rand(0, 15)] as $me) {
            $person = scopePerson($tenant, $employees[$me]['id'], scopeViewGrants($scope));
            // A deleted employee has no placement; a deleted department is not in the tree.
            $myDepartment = $employees[$me]['deleted'] ? null : $employees[$me]['department'];
            $tree = $below($myDepartment);

            [$wantEmployees, $wantDepartments] = match ($scope) {
                'TENANT' => [$liveEmployees, $liveDepartments],
                'OWN' => [in_array($me, $liveEmployees, true) ? [$me] : [], $myDepartment !== null && ! $departments[$myDepartment]['deleted'] ? [$myDepartment] : []],
                'DEPARTMENT' => [array_values(array_filter($liveEmployees, fn ($i) => in_array($employees[$i]['department'], $tree, true))), $tree],
            };

            $request = scopeRequest($person);
            $employeesReached = scopeReached($tenant, $request, 'employees');
            $departmentsReached = scopeReached($tenant, $request, 'departments');

            $label = "seed {$seed}, {$scope}, person E".sprintf('%02d', $me);
            expect($employeesReached['query'])->toBe($codesOf($wantEmployees, 'E'), "{$label}: employees, query")
                ->and($employeesReached['records'])->toBe($codesOf($wantEmployees, 'E'), "{$label}: employees, records")
                ->and($departmentsReached['query'])->toBe($codesOf($wantDepartments, 'D'), "{$label}: departments, query")
                ->and($departmentsReached['records'])->toBe($codesOf($wantDepartments, 'D'), "{$label}: departments, records");
        }
    }
})->with([1, 2, 3, 4, 5, 6])->group('scope', 'rbac');

it('refuses to guess for a scope nothing implements yet', function (string $scope) {
    $world = scopeWorld();
    $person = scopePerson($world['tenant'], $world['emp']['E-hq'], ['employee.view' => $scope]);
    $request = scopeRequest($person);
    $record = TenantRun::as($world['tenant'], fn () => Employee::query()->firstOrFail());

    expect(fn () => TenantRun::as($world['tenant'], fn () => app(DataScopeFilter::class)->apply(Employee::query(), $request, 'employee.view', ScopeColumns::employees())))
        ->toThrow(UnsupportedDataScopeException::class, UnsupportedDataScopeException::CODE)
        ->and(fn () => TenantRun::as($world['tenant'], fn () => app(DataScopeFilter::class)->covers($request, 'employee.view', $record)))
        ->toThrow(UnsupportedDataScopeException::class, $scope);
})->with(['TEAM', 'PARTICIPANT'])->group('scope', 'rbac');

it('reaches nothing for a caller that is not a person, has no tenant to act in, or asks for an unknown permission', function () {
    $world = scopeWorld();
    $record = TenantRun::as($world['tenant'], fn () => Employee::query()->firstOrFail());
    $filter = app(DataScopeFilter::class);
    $person = scopePerson($world['tenant'], $world['emp']['E-hq'], scopeViewGrants('TENANT'));

    $anonymous = scopeRequest(null);
    $integration = scopeRequest(new class
    {
        public function getAuthIdentifier(): string
        {
            return 'not-a-person';
        }
    });
    foreach ([$anonymous, $integration] as $request) {
        expect(scopeReached($world['tenant'], $request, 'employees'))->toBe(['query' => [], 'records' => []]);
    }

    // The person holds the permission, but nothing says which workspace this is.
    $none = DB::table('employees');
    $filter->apply($none, scopeRequest($person), 'employee.view', ScopeColumns::employees());
    expect($none->toSql())->toContain('false')
        ->and($filter->covers(scopeRequest($person), 'employee.view', $record))->toBeFalse();

    expect(fn () => TenantRun::as($world['tenant'], fn () => $filter->covers(scopeRequest($person), 'employee.fly', $record)))
        ->toThrow(InvalidArgumentException::class);
})->group('scope', 'rbac');

it('refuses a table that cannot be narrowed by the scope it is asked for', function () {
    $world = scopeWorld();
    $person = scopePerson($world['tenant'], $world['emp']['E-hq'], ['employee.view' => 'DEPARTMENT']);

    expect(fn () => new ScopeColumns(null, null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => TenantRun::as($world['tenant'], fn () => app(DataScopeFilter::class)->apply(Employee::query(), scopeRequest($person), 'employee.view', new ScopeColumns('employees.id', null))))
        ->toThrow(LogicException::class);
})->group('scope', 'rbac');

it('works out what a person reaches once per request, however many records it is asked about, and never keeps it longer', function () {
    $world = scopeWorld();
    foreach (range(1, 30) as $i) {
        Fx::employee($world['tenant'], "X{$i}", $world['dept']['NORTH']);
    }
    $person = scopePerson($world['tenant'], $world['emp']['E-north'], ['employee.view' => 'DEPARTMENT']);

    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });

    TenantRun::as($world['tenant'], function () use ($person, &$log, $world) {
        $filter = app(DataScopeFilter::class);
        $records = Employee::query()->get();
        $first = $records->firstOrFail();
        $queries = function (Closure $ask) use (&$log): int {
            $before = count($log);
            $ask();

            return count($log) - $before;
        };

        $filter->covers(scopeRequest($person), 'employee.view', $first); // warms the permission cache
        $one = $queries(fn () => $filter->covers(scopeRequest($person), 'employee.view', $first));
        $request = scopeRequest($person);
        $all = $queries(fn () => $records->each(fn ($record) => $filter->covers($request, 'employee.view', $record)));

        expect($records)->toHaveCount(37)
            ->and($all)->toBe($one);

        // Moving the employee to another department changes the answer for the next request, not for this one.
        $field = $records->where('employee_code', 'E-field')->firstOrFail();
        Fx::db()->table('employees')->where('id', $world['emp']['E-north'])->update(['department_id' => $world['dept']['SUPPORT']]);
        expect($filter->covers($request, 'employee.view', $field))->toBeTrue()
            ->and($filter->covers(scopeRequest($person), 'employee.view', $field))->toBeFalse();
    });
})->group('scope', 'rbac');
