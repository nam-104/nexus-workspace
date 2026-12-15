<?php

use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P1-11, step 11.3: GET /employees and GET /departments list what the data scope of employee.view and
// department.view reaches, and nothing else, with the filters, order and pages of ListQuery.

const EMPLOYEES_URI = '/api/v1/employees';
const DEPARTMENTS_URI = '/api/v1/departments';

/**
 * @return TestResponse<Response>
 */
function listAs(string $token, string $tenant, string $uri): TestResponse
{
    return Http::send('GET', $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant]);
}

/**
 * A person of the world with a phone token.
 *
 * @param  array{tenant: string, dept: array<string, string>, emp: array<string, string>}  $world
 * @param  array<string, string>|string|null  $grant
 * @return array{0: string, 1: string} user id, token
 */
function listPerson(array $world, ?string $own, array|string|null $grant): array
{
    $user = ScopeFixtures::person($world['tenant'], $own === null ? null : $world['emp'][$own], $grant === null ? [] : ScopeFixtures::viewGrants($grant));

    return [(string) $user->id, ScopeFixtures::token($user)];
}

it('lists the employees and departments the scope reaches, with the right total', function (?string $own, string|array|null $grant, array $employees, array $departments) {
    $world = ScopeFixtures::world();
    [, $token] = listPerson($world, $own, $grant);
    $holds = fn (string $permission) => is_array($grant) ? array_key_exists($permission, $grant) && ! str_ends_with($permission, '.update') : $grant !== null;

    $employeeList = listAs($token, $world['tenant'], EMPLOYEES_URI.'?per_page=100');
    $departmentList = listAs($token, $world['tenant'], DEPARTMENTS_URI.'?per_page=100');

    if (! $holds('employee.view')) {
        $employeeList->assertForbidden();
        $departmentList->assertForbidden();

        return;
    }

    $employeeList->assertOk();
    $departmentList->assertOk();
    expect($employeeList->json('data.*.employee_code'))->toBe($employees)
        ->and($employeeList->json('meta.total'))->toBe(count($employees))
        ->and($departmentList->json('data.*.code'))->toBe($departments)
        ->and($departmentList->json('meta.total'))->toBe(count($departments));
})->with('scope reach')->group('auth', 'scope', 'rbac');

it('shows only the fields of the resource, never the account behind an employee', function () {
    $world = ScopeFixtures::world();
    [, $token] = listPerson($world, 'E-hq', 'TENANT');

    $employee = listAs($token, $world['tenant'], EMPLOYEES_URI.'?filter[department_id]='.$world['dept']['HQ'])->assertOk()->json('data.0');
    $department = listAs($token, $world['tenant'], DEPARTMENTS_URI.'?filter[code]=HQ')->assertOk()->json('data.0');

    expect(array_keys($employee))->toBe(['id', 'employee_code', 'full_name', 'email', 'phone', 'status', 'department_id', 'position_id', 'joined_date', 'created_at'])
        ->and(array_keys($department))->toBe(['id', 'parent_id', 'name', 'code', 'created_at'])
        ->and($employee['department_id'])->toBe($world['dept']['HQ'])
        ->and($department['parent_id'])->toBeNull();
})->group('auth', 'scope');

it('never lists a row of another workspace', function () {
    $mine = ScopeFixtures::world();
    $theirs = ScopeFixtures::world();
    [, $token] = listPerson($mine, 'E-hq', 'TENANT');

    $ids = listAs($token, $mine['tenant'], EMPLOYEES_URI.'?per_page=100')->assertOk()->json('data.*.id');

    expect($ids)->toHaveCount(7)
        ->and(array_intersect($ids, array_values($theirs['emp'])))->toBe([])
        ->and(listAs($token, $mine['tenant'], EMPLOYEES_URI.'?filter[department_id]='.$theirs['dept']['HQ'])->json('data'))->toBe([]);
})->group('auth', 'scope', 'rls');

it('lets a filter narrow the scope and never widen it', function () {
    $world = ScopeFixtures::world();
    [, $token] = listPerson($world, 'E-north', 'DEPARTMENT');
    $codes = fn (string $uri) => listAs($token, $world['tenant'], $uri)->assertOk()->json('data.*.employee_code');

    expect($codes(EMPLOYEES_URI))->toBe(['E-field', 'E-north'])
        // a department of the scope
        ->and($codes(EMPLOYEES_URI.'?filter[department_id]='.$world['dept']['FIELD']))->toBe(['E-field'])
        // departments outside the scope: nothing, not their employees
        ->and($codes(EMPLOYEES_URI.'?filter[department_id]='.$world['dept']['SUPPORT']))->toBe([])
        ->and($codes(EMPLOYEES_URI.'?filter[department_id]='.$world['dept']['HQ']))->toBe([])
        // the department itself, not the ones below it
        ->and($codes(EMPLOYEES_URI.'?filter[department_id]='.$world['dept']['NORTH']))->toBe(['E-north'])
        ->and($codes(EMPLOYEES_URI.'?filter[status]=ACTIVE'))->toBe(['E-field', 'E-north'])
        ->and($codes(EMPLOYEES_URI.'?filter[status]=TERMINATED'))->toBe([]);

    $departments = fn (string $uri) => listAs($token, $world['tenant'], $uri)->assertOk()->json('data.*.code');
    expect($departments(DEPARTMENTS_URI.'?filter[parent_id]='.$world['dept']['NORTH']))->toBe(['FIELD'])
        ->and($departments(DEPARTMENTS_URI.'?filter[parent_id]='.$world['dept']['HQ']))->toBe([])
        ->and($departments(DEPARTMENTS_URI.'?filter[code]=SUPPORT'))->toBe([])
        ->and($departments(DEPARTMENTS_URI.'?filter[code]=FIELD'))->toBe(['FIELD']);
})->group('auth', 'scope');

it('sorts, pages and counts inside the scope', function () {
    $world = ScopeFixtures::world();
    foreach (range(1, 25) as $i) {
        Fx::employee($world['tenant'], sprintf('N-%02d', $i), $world['dept']['NORTH']);
    }
    [, $token] = listPerson($world, 'E-north', 'DEPARTMENT');
    $page = fn (string $query) => listAs($token, $world['tenant'], EMPLOYEES_URI.'?'.$query)->assertOk();

    // 25 + E-north + E-field in the scope; the other five employees of the workspace are not counted.
    $all = ['E-field', 'E-north', ...array_map(fn (int $i) => sprintf('N-%02d', $i), range(1, 25))];
    $third = $page('sort=employee_code&per_page=10&page=3');

    expect($third->json('meta'))->toBe(['current_page' => 3, 'per_page' => 10, 'total' => 27])
        ->and($third->json('data.*.employee_code'))->toBe(array_slice($all, 20))
        ->and($page('sort=-employee_code&per_page=2')->json('data.*.employee_code'))->toBe(['N-25', 'N-24'])
        ->and($page('per_page=100')->json('data'))->toHaveCount(27)
        ->and($page('')->json('meta.per_page'))->toBe(20)
        ->and($page('per_page=500')->json('meta.per_page'))->toBe(100);
})->group('auth', 'scope');

it('refuses a sort, a filter or a page the endpoint does not offer, and a filter that is not an id', function (string $uri) {
    $world = ScopeFixtures::world();
    [, $token] = listPerson($world, 'E-hq', 'TENANT');

    listAs($token, $world['tenant'], $uri)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
})->with([
    'sort by a column that is not offered' => [EMPLOYEES_URI.'?sort=email'],
    'sort of departments by a column that is not offered' => [DEPARTMENTS_URI.'?sort=parent_id'],
    'filter by a column that is not offered' => [EMPLOYEES_URI.'?filter[email]=x'],
    'department filter that is not a UUID' => [EMPLOYEES_URI.'?filter[department_id]=north'],
    'parent filter that is not a UUID' => [DEPARTMENTS_URI.'?filter[parent_id]=hq'],
    'no rows a page' => [EMPLOYEES_URI.'?per_page=0'],
])->group('auth', 'scope');

it('keeps the same statements for one row and for forty', function (string $uri) {
    Carbon::setTestNow(Carbon::now());
    $world = ScopeFixtures::world();
    [, $token] = listPerson($world, 'E-north', 'DEPARTMENT');

    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $queries = function () use ($token, $world, $uri, &$log): int {
        $before = count($log);
        listAs($token, $world['tenant'], $uri)->assertOk();

        return count($log) - $before;
    };

    $queries(); // warms the token's last use and the permission cache
    $few = $queries();
    foreach (range(1, 40) as $i) {
        Fx::employee($world['tenant'], "X{$i}", $world['dept']['FIELD']);
        Fx::department($world['tenant'], "X{$i}", $world['dept']['NORTH']);
    }
    $many = $queries();

    expect($many)->toBe($few, "few:\n".implode("\n", array_slice($log, 0, 40)));
})->with([EMPLOYEES_URI, DEPARTMENTS_URI])->group('auth', 'scope');

it('answers people with the permission, refuses everyone else, and tells integration tokens and strangers apart', function () {
    $world = ScopeFixtures::world();
    $tenant = $world['tenant'];
    [, $owner] = listPerson($world, null, null);
    Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->update(['is_owner' => true]);
    [, $none] = listPerson($world, null, null);
    [, $viewer] = listPerson($world, 'E-hq', 'TENANT');
    $secret = (string) Http::send('POST', '/api/v1/integration-tokens', ['Authorization' => 'Bearer '.$owner, 'X-Tenant-ID' => $tenant], ['name' => 'ERP', 'abilities' => ['*']])->json('data.token');

    foreach ([EMPLOYEES_URI, DEPARTMENTS_URI] as $uri) {
        listAs($viewer, $tenant, $uri)->assertOk();
        listAs($none, $tenant, $uri)->assertForbidden();
        Http::send('GET', $uri, ['Authorization' => 'Bearer '.$secret])->assertForbidden();
        Http::send('GET', $uri, ['X-Tenant-ID' => $tenant])->assertUnauthorized();
    }
})->group('auth', 'scope', 'sec');

it('answers a server error, not an empty list, when a scope is given that nothing implements yet', function (string $uri) {
    $world = ScopeFixtures::world();
    [, $token] = listPerson($world, 'E-hq', ['employee.view' => 'PARTICIPANT', 'department.view' => 'PARTICIPANT']);

    listAs($token, $world['tenant'], $uri)->assertStatus(500)->assertJsonPath('error.code', 'server_error');
})->with([EMPLOYEES_URI, DEPARTMENTS_URI])->group('auth', 'scope', 'rbac');

it('lists the own row and the teammates for TEAM, with the right total, and no departments for a TEAM grant by hand', function () {
    $world = ScopeFixtures::world();
    $teamId = Fx::team($world['tenant'], $world['dept']['SALES'], 'sales team');
    foreach (['E-sales1', 'E-field'] as $code) {
        Fx::teamMember($world['tenant'], $teamId, $world['emp'][$code]);
    }
    [, $token] = listPerson($world, 'E-sales1', ['employee.view' => 'TEAM', 'department.view' => 'TEAM']);

    $employees = listAs($token, $world['tenant'], EMPLOYEES_URI.'?per_page=100')->assertOk();
    expect($employees->json('data.*.employee_code'))->toEqualCanonicalizing(['E-sales1', 'E-field'])
        ->and($employees->json('meta.total'))->toBe(2);

    // department.view does not offer TEAM, so this only happens when the data was changed by hand: nothing, not a 500.
    $departments = listAs($token, $world['tenant'], DEPARTMENTS_URI.'?per_page=100')->assertOk();
    expect($departments->json('data'))->toBe([])
        ->and($departments->json('meta.total'))->toBe(0);
})->group('auth', 'scope', 'rbac');

it('leaves out a department that was deleted, and the ones that hang from it, for a person of a department', function () {
    $world = ScopeFixtures::world();
    [, $token] = listPerson($world, 'E-sales1', 'DEPARTMENT');
    Fx::db()->table('departments')->where('id', $world['dept']['NORTH'])->update(['deleted_at' => now()]);

    $codes = listAs($token, $world['tenant'], DEPARTMENTS_URI)->assertOk()->json('data.*.code');

    expect($codes)->toBe(['SALES']);
})->group('auth', 'scope');

it('asks each list for its own permission, not for the one of the other', function () {
    $world = ScopeFixtures::world();
    [, $employeesOnly] = listPerson($world, 'E-hq', ['employee.view' => 'TENANT']);
    [, $departmentsOnly] = listPerson($world, 'E-sales1', ['department.view' => 'TENANT']);

    listAs($employeesOnly, $world['tenant'], EMPLOYEES_URI)->assertOk();
    listAs($employeesOnly, $world['tenant'], DEPARTMENTS_URI)->assertForbidden();
    listAs($departmentsOnly, $world['tenant'], DEPARTMENTS_URI)->assertOk();
    listAs($departmentsOnly, $world['tenant'], EMPLOYEES_URI)->assertForbidden();
})->group('auth', 'scope', 'rbac', 'sec');
