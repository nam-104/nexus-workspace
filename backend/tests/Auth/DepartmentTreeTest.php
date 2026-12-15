<?php

use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P2-01: GET /departments/tree gives the departments the department.view scope reaches as a nested tree. A person
// whose scope starts below the top sees the highest department they reach as a root.

const DEPARTMENT_TREE_URI = '/api/v1/departments/tree';

/**
 * @param  array{tenant: string, dept: array<string, string>, emp: array<string, string>}  $world
 * @return TestResponse<Response>
 */
function departmentTreeFor(array $world, ?string $own, ?string $scope): TestResponse
{
    $grants = $scope === null ? [] : ['department.view' => $scope];
    // A new person per call; the one of the call before is done with, so the employee passes to the new one.
    $token = ScopeFixtures::token(ScopeFixtures::person($world['tenant'], $own === null ? null : $world['emp'][$own], $grants, takeOver: true));

    return Http::send('GET', DEPARTMENT_TREE_URI, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $world['tenant']]);
}

/**
 * The tree as nested codes, so a test reads the shape and not the ids.
 *
 * @param  list<array<string, mixed>>  $nodes
 * @return list<array{code: string, children: list<mixed>}>
 */
function departmentTreeShape(array $nodes): array
{
    return array_map(fn (array $node) => ['code' => $node['code'], 'children' => departmentTreeShape($node['children'])], $nodes);
}

it('returns the whole tree for TENANT scope, siblings by name', function () {
    $world = ScopeFixtures::world();

    $response = departmentTreeFor($world, 'E-hq', 'TENANT')->assertOk();

    expect(departmentTreeShape($response->json('data')))->toBe([
        ['code' => 'HQ', 'children' => [
            ['code' => 'SALES', 'children' => [
                ['code' => 'NORTH', 'children' => [
                    ['code' => 'FIELD', 'children' => []],
                ]],
            ]],
            ['code' => 'SUPPORT', 'children' => []],
        ]],
    ]);
    expect(array_keys($response->json('data.0')))->toBe(['id', 'parent_id', 'name', 'code', 'children'])
        ->and($response->json('data.0.id'))->toBe($world['dept']['HQ'])
        ->and($response->json('data.0.parent_id'))->toBeNull()
        ->and($response->json('data.0.children.0.parent_id'))->toBe($world['dept']['HQ'])
        ->and($response->json())->not->toHaveKey('meta');
})->group('auth', 'tenant');

it('makes the highest visible department a root for narrower scopes', function () {
    $world = ScopeFixtures::world();

    $department = departmentTreeFor($world, 'E-sales1', 'DEPARTMENT')->assertOk();
    expect(departmentTreeShape($department->json('data')))->toBe([
        ['code' => 'SALES', 'children' => [['code' => 'NORTH', 'children' => [['code' => 'FIELD', 'children' => []]]]]],
    ])
        // Still the real parent, even though that parent is not in the answer.
        ->and($department->json('data.0.parent_id'))->toBe($world['dept']['HQ']);

    expect(departmentTreeShape(departmentTreeFor($world, 'E-sales1', 'OWN')->assertOk()->json('data')))->toBe([['code' => 'SALES', 'children' => []]]);
})->group('auth', 'tenant');

it('hides a soft-deleted department', function () {
    $world = ScopeFixtures::world();
    Fx::db()->table('departments')->where('id', $world['dept']['SUPPORT'])->update(['deleted_at' => now()]);

    $codes = departmentTreeShape(departmentTreeFor($world, 'E-hq', 'TENANT')->assertOk()->json('data.0.children'));

    expect(array_column($codes, 'code'))->toBe(['SALES']);
})->group('auth', 'tenant');

it('returns an empty list for someone with no department', function (?string $own, ?string $scope) {
    $world = ScopeFixtures::world();

    departmentTreeFor($world, $own, $scope)->assertOk()->assertExactJson(['data' => []]);
})->with([
    'DEPARTMENT without an employee' => [null, 'DEPARTMENT'],
    'DEPARTMENT with an employee in no department' => ['E-loose', 'DEPARTMENT'],
    'OWN with an employee in no department' => ['E-loose', 'OWN'],
])->group('auth', 'tenant');

it('refuses someone without department.view, and someone not signed in', function () {
    $world = ScopeFixtures::world();

    departmentTreeFor($world, 'E-hq', null)->assertForbidden();
    Http::send('GET', DEPARTMENT_TREE_URI, ['X-Tenant-ID' => $world['tenant']])->assertUnauthorized();
})->group('auth', 'tenant', 'sec');

it('reads with a constant number of queries however big the tree is', function () {
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    $world = ScopeFixtures::world();
    $token = ScopeFixtures::token(ScopeFixtures::person($world['tenant'], $world['emp']['E-hq'], ['department.view' => 'TENANT']));
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $queries = function () use ($token, $world, &$log): array {
        $before = count($log);
        Http::send('GET', DEPARTMENT_TREE_URI, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $world['tenant']])->assertOk();

        return array_slice($log, $before);
    };

    $queries();
    $few = $queries();
    $parent = $world['dept']['FIELD'];
    foreach (range(1, 30) as $i) {
        $parent = Fx::department($world['tenant'], "X{$i}", $i % 3 === 0 ? $world['dept']['HQ'] : $parent);
    }
    $many = $queries();

    Carbon::setTestNow();

    expect($many)->toBe($few);
})->group('auth', 'tenant');
