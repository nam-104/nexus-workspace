<?php

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P2-01: the write side of /departments (docs/plan/p2-01-departments-ke-hoach.md). Every case runs through the
// HTTP API, as a person with a phone token, so the middleware, the request validation and the scope checks all count.

const DEPARTMENT_WRITE_URI = '/api/v1/departments';

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function departmentCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * A person of the world holding the given scope on every department.* permission (or nothing), with a phone token.
 *
 * @param  array{tenant: string, dept: array<string, string>, emp: array<string, string>}  $world
 */
function departmentWriter(array $world, ?string $own, ?string $scope): string
{
    $grants = $scope === null ? [] : array_fill_keys(['department.view', 'department.create', 'department.update', 'department.delete'], $scope);

    return ScopeFixtures::token(ScopeFixtures::person($world['tenant'], $own === null ? null : $world['emp'][$own], $grants));
}

it('creates a root department for a person with department.create at TENANT', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    $response = departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, ['name' => 'Legal', 'code' => 'LEGAL'])->assertCreated();

    expect(array_keys($response->json('data')))->toBe(['id', 'parent_id', 'name', 'code', 'created_at'])
        ->and($response->json('data.parent_id'))->toBeNull()
        ->and($response->json('data.code'))->toBe('LEGAL')
        ->and(Fx::db()->table('departments')->where('id', $response->json('data.id'))->where('tenant_id', $world['tenant'])->exists())->toBeTrue();

    $audit = Fx::db()->table('audit_logs')->where('action', 'department.created')->firstOrFail();
    expect($audit->resource_type)->toBe('department')
        ->and($audit->resource_id)->toBe($response->json('data.id'))
        ->and(json_decode($audit->new_values, true))->toEqual(['name' => 'Legal', 'code' => 'LEGAL', 'parent_id' => null]);
})->group('auth', 'tenant');

it('creates a child under any department at TENANT, and inside the subtree for DEPARTMENT scope', function (string $own, string $scope, string $parent) {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, $own, $scope);

    $response = departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, ['name' => 'New', 'code' => 'NEW', 'parent_id' => $world['dept'][$parent]])->assertCreated();

    expect($response->json('data.parent_id'))->toBe($world['dept'][$parent]);
})->with([
    'TENANT under a leaf' => ['E-hq', 'TENANT', 'FIELD'],
    'TENANT under the root' => ['E-hq', 'TENANT', 'HQ'],
    'DEPARTMENT under a descendant' => ['E-sales1', 'DEPARTMENT', 'NORTH'],
    'DEPARTMENT under their own department' => ['E-sales1', 'DEPARTMENT', 'SALES'],
])->group('auth', 'tenant');

it('refuses a root department to DEPARTMENT and OWN scope', function (string $scope) {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-sales1', $scope);

    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, ['name' => 'Legal', 'code' => 'LEGAL'])
        ->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    expect(Fx::db()->table('departments')->where('code', 'LEGAL')->exists())->toBeFalse();
})->with(['DEPARTMENT', 'OWN'])->group('auth', 'tenant');

it('refuses a parent outside the scope', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-sales1', 'DEPARTMENT');

    foreach (['SUPPORT', 'HQ'] as $outside) {
        departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, ['name' => 'New', 'code' => 'NEW', 'parent_id' => $world['dept'][$outside]])
            ->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    }
    expect(Fx::db()->table('departments')->where('code', 'NEW')->exists())->toBeFalse();
})->group('auth', 'tenant');

it('answers 422 department_parent_not_found for a missing, soft-deleted or foreign parent', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');
    $gone = Fx::department($world['tenant'], 'GONE', $world['dept']['HQ']);
    Fx::db()->table('departments')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::department(Fx::tenant(), 'THEIRS');

    foreach ([(string) Str::uuid(), $gone, $foreign] as $parent) {
        departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, ['name' => 'New', 'code' => 'NEW', 'parent_id' => $parent])
            ->assertStatus(422)->assertJsonPath('error.code', 'department_parent_not_found');
    }
    expect(Fx::db()->table('departments')->where('code', 'NEW')->exists())->toBeFalse();
})->group('auth', 'tenant');

it('answers 409 department_code_taken for a live code, and lets a soft-deleted code be reused', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, ['name' => 'Again', 'code' => 'SALES'])
        ->assertStatus(409)->assertJsonPath('error.code', 'department_code_taken');

    Fx::db()->table('departments')->where('id', $world['dept']['SUPPORT'])->update(['deleted_at' => now()]);
    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, ['name' => 'Support again', 'code' => 'SUPPORT'])->assertCreated();
})->group('auth', 'tenant');

it('allows the same code in another workspace', function () {
    $world = ScopeFixtures::world();
    Fx::department(Fx::tenant(), 'LEGAL');
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, ['name' => 'Legal', 'code' => 'LEGAL'])->assertCreated();
})->group('auth', 'tenant');

it('refuses bad input with validation_failed', function (array $body) {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, $body)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->with([
    'no name' => [['code' => 'LEGAL']],
    'lower-case code' => [['name' => 'Legal', 'code' => 'legal']],
    'code of 51 characters' => [['name' => 'Legal', 'code' => str_repeat('A', 51)]],
    'code starting with a dash' => [['name' => 'Legal', 'code' => '-LEGAL']],
    'control character in the name' => [['name' => "Le\x00gal", 'code' => 'LEGAL']],
    'parent that is not a uuid' => [['name' => 'Legal', 'code' => 'LEGAL', 'parent_id' => 'abc']],
    'parent that is an array' => [['name' => 'Legal', 'code' => 'LEGAL', 'parent_id' => ['x']]],
])->group('auth', 'tenant', 'sec');

it('refuses someone without department.create, someone not signed in and an integration token', function () {
    $world = ScopeFixtures::world();
    $body = ['name' => 'Legal', 'code' => 'LEGAL'];

    departmentCall(departmentWriter($world, 'E-hq', null), $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, $body)->assertForbidden();
    Http::send('POST', DEPARTMENT_WRITE_URI, ['X-Tenant-ID' => $world['tenant']], $body)->assertUnauthorized();

    $id = Fx::integrationToken($world['tenant'], 'ERP', null, 'department-secret');
    departmentCall($id.'|department-secret', $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, $body)->assertForbidden();

    expect(Fx::db()->table('departments')->where('code', 'LEGAL')->exists())->toBeFalse();
})->group('auth', 'tenant', 'sec');

it('renames a department and changes its code', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    $response = departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], ['name' => 'Customer care', 'code' => 'CARE'])->assertOk();

    expect($response->json('data'))->toMatchArray(['id' => $world['dept']['SUPPORT'], 'name' => 'Customer care', 'code' => 'CARE', 'parent_id' => $world['dept']['HQ']]);
    $audit = Fx::db()->table('audit_logs')->where('action', 'department.updated')->firstOrFail();
    expect($audit->resource_id)->toBe($world['dept']['SUPPORT'])
        ->and(json_decode($audit->old_values, true))->toEqual(['name' => 'Dept SUPPORT', 'code' => 'SUPPORT'])
        ->and(json_decode($audit->new_values, true))->toEqual(['name' => 'Customer care', 'code' => 'CARE']);

    // One field alone leaves the other as it was, and only the changed field is audited.
    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], ['name' => 'Care'])->assertOk()->assertJsonPath('data.code', 'CARE');
    $last = Fx::db()->table('audit_logs')->where('action', 'department.updated')->orderByDesc('id')->firstOrFail();
    expect(json_decode($last->new_values, true))->toEqual(['name' => 'Care']);
})->group('auth', 'tenant');

it('answers 404 for an unknown, soft-deleted or foreign department', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');
    $gone = Fx::department($world['tenant'], 'GONE', $world['dept']['HQ']);
    Fx::db()->table('departments')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::department(Fx::tenant(), 'THEIRS');

    foreach ([(string) Str::uuid(), $gone, $foreign] as $id) {
        departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$id, ['name' => 'X'])->assertNotFound();
    }
    // Not even a bad body changes the answer: the node is looked up first.
    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$foreign, ['code' => 'bad'])->assertNotFound();
    expect(Fx::db()->table('departments')->where('id', $foreign)->value('name'))->toBe('Dept THEIRS');
})->group('auth', 'tenant');

it('answers 403 for a department outside the scope', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-sales1', 'DEPARTMENT');

    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], ['name' => 'X'])
        ->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['NORTH'], ['name' => 'North'])->assertOk();
    expect(Fx::db()->table('departments')->where('id', $world['dept']['SUPPORT'])->value('name'))->toBe('Dept SUPPORT');
})->group('auth', 'tenant');

it('answers 409 when the new code belongs to another live department, and lets a department keep its own', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], ['code' => 'SALES'])
        ->assertStatus(409)->assertJsonPath('error.code', 'department_code_taken');
    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], ['name' => 'Support', 'code' => 'SUPPORT'])->assertOk();

    Fx::db()->table('departments')->where('id', $world['dept']['FIELD'])->update(['deleted_at' => now()]);
    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], ['code' => 'FIELD'])->assertOk();
})->group('auth', 'tenant');

it('answers 422 with neither name nor code, and for a lowercase code', function (array $body) {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], $body)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->with([
    'empty body' => [[]],
    'only parent_id' => [['parent_id' => null]],
    'lower-case code' => [['code' => 'care']],
    'empty name' => [['name' => '']],
    'name that is an array' => [['name' => ['x']]],
])->group('auth', 'tenant', 'sec');

it('writes no audit row for a PATCH that changes nothing', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], ['name' => 'Dept SUPPORT', 'code' => 'SUPPORT'])->assertOk();

    expect(Fx::db()->table('audit_logs')->where('action', 'department.updated')->count())->toBe(0);
})->group('auth', 'tenant');

it('does not let PATCH move a department or change what is not its to change', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'PATCH', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], ['name' => 'Care', 'parent_id' => $world['dept']['FIELD'], 'tenant_id' => (string) Str::uuid(), 'deleted_at' => now()->toIso8601String()])->assertOk();

    $row = Fx::db()->table('departments')->where('id', $world['dept']['SUPPORT'])->firstOrFail();
    expect($row->parent_id)->toBe($world['dept']['HQ'])
        ->and($row->tenant_id)->toBe($world['tenant'])
        ->and($row->deleted_at)->toBeNull();
})->group('auth', 'tenant', 'sec');

/**
 * The parent of a department, straight from the table.
 */
function parentOf(string $id): ?string
{
    $parent = Fx::db()->table('departments')->where('id', $id)->value('parent_id');

    return $parent === null ? null : (string) $parent;
}

it('moves a department under a new parent, and its descendants go with it', function () {
    $world = ScopeFixtures::world();
    $d = $world['dept'];
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    $response = departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$d['NORTH'].'/move', ['parent_id' => $d['SUPPORT']])->assertOk();

    expect($response->json('data'))->toMatchArray(['id' => $d['NORTH'], 'parent_id' => $d['SUPPORT']])
        ->and(parentOf($d['FIELD']))->toBe($d['NORTH']);
    $audit = Fx::db()->table('audit_logs')->where('action', 'department.moved')->firstOrFail();
    expect($audit->resource_id)->toBe($d['NORTH'])
        ->and(json_decode($audit->old_values, true))->toEqual(['parent_id' => $d['SALES']])
        ->and(json_decode($audit->new_values, true))->toEqual(['parent_id' => $d['SUPPORT']]);
})->group('auth', 'tenant');

it('moves a department to the root at TENANT', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'].'/move', ['parent_id' => null])
        ->assertOk()->assertJsonPath('data.parent_id', null);

    expect(parentOf($world['dept']['SUPPORT']))->toBeNull();
})->group('auth', 'tenant');

it('answers 200 and writes no audit entry when the parent does not change', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'].'/move', ['parent_id' => $world['dept']['HQ']])
        ->assertOk()->assertJsonPath('data.parent_id', $world['dept']['HQ']);
    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$world['dept']['HQ'].'/move', ['parent_id' => null])->assertOk();

    expect(Fx::db()->table('audit_logs')->where('action', 'department.moved')->count())->toBe(0);
})->group('auth', 'tenant');

it('refuses to move a department under itself or any descendant', function (string $node, string $target) {
    $world = ScopeFixtures::world();
    $d = $world['dept'];
    $token = departmentWriter($world, 'E-hq', 'TENANT');
    $before = Fx::db()->table('departments')->orderBy('code')->pluck('parent_id', 'code')->all();

    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$d[$node].'/move', ['parent_id' => $d[$target]])
        ->assertStatus(422)->assertJsonPath('error.code', 'department_cycle');

    expect(Fx::db()->table('departments')->orderBy('code')->pluck('parent_id', 'code')->all())->toBe($before)
        ->and(Fx::db()->table('audit_logs')->where('action', 'department.moved')->count())->toBe(0);
})->with([
    'under itself' => ['SALES', 'SALES'],
    'under its child' => ['SALES', 'NORTH'],
    'under a grandchild, three levels down' => ['SALES', 'FIELD'],
    'the root under a leaf' => ['HQ', 'FIELD'],
])->group('auth', 'tenant', 'sec');

it('answers 422 for a soft-deleted, missing or foreign new parent', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');
    $gone = Fx::department($world['tenant'], 'GONE', $world['dept']['HQ']);
    Fx::db()->table('departments')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::department(Fx::tenant(), 'THEIRS');

    foreach ([(string) Str::uuid(), $gone, $foreign] as $parent) {
        departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'].'/move', ['parent_id' => $parent])
            ->assertStatus(422)->assertJsonPath('error.code', 'department_parent_not_found');
    }
    expect(parentOf($world['dept']['SUPPORT']))->toBe($world['dept']['HQ']);
})->group('auth', 'tenant');

it('answers 422 when parent_id is missing from the body, and never reads that as "to the root"', function (array $body) {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'].'/move', $body)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    expect(parentOf($world['dept']['SUPPORT']))->toBe($world['dept']['HQ']);
})->with([
    'empty body' => [[]],
    'another field' => [['name' => 'X']],
    'not a uuid' => [['parent_id' => 'abc']],
    'an array' => [['parent_id' => ['x']]],
])->group('auth', 'tenant', 'sec');

it('answers 404 for an unknown, soft-deleted or foreign department, before anything else', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');
    $gone = Fx::department($world['tenant'], 'GONE', $world['dept']['HQ']);
    Fx::db()->table('departments')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::department(Fx::tenant(), 'THEIRS');

    foreach ([(string) Str::uuid(), $gone, $foreign] as $id) {
        departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$id.'/move', ['parent_id' => $world['dept']['HQ']])->assertNotFound();
    }
    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$foreign.'/move', [])->assertNotFound();
})->group('auth', 'tenant');

it('needs both the department and the new parent inside the DEPARTMENT scope', function () {
    $world = ScopeFixtures::world();
    $d = $world['dept'];
    $token = departmentWriter($world, 'E-sales1', 'DEPARTMENT'); // reaches SALES, NORTH, FIELD
    $move = fn (string $node, ?string $parent) => departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$d[$node].'/move', ['parent_id' => $parent === null ? null : $d[$parent]]);

    $move('FIELD', 'SUPPORT')->assertForbidden()->assertJsonPath('error.code', 'forbidden'); // target outside
    $move('SUPPORT', 'NORTH')->assertForbidden(); // source outside
    $move('NORTH', null)->assertForbidden(); // a root needs the whole workspace
    expect(parentOf($d['FIELD']))->toBe($d['NORTH'])
        ->and(parentOf($d['SUPPORT']))->toBe($d['HQ'])
        ->and(parentOf($d['NORTH']))->toBe($d['SALES']);

    $move('FIELD', 'SALES')->assertOk();
    expect(parentOf($d['FIELD']))->toBe($d['SALES']);
})->group('auth', 'tenant');

it('changes what a narrower scope sees once a department is moved out of it (P1-11)', function () {
    $world = ScopeFixtures::world();
    $d = $world['dept'];
    $tenantWide = departmentWriter($world, 'E-hq', 'TENANT');
    $narrow = departmentWriter($world, 'E-sales1', 'DEPARTMENT');
    $list = fn () => departmentCall($narrow, $world['tenant'], 'GET', DEPARTMENT_WRITE_URI.'?per_page=100')->assertOk()->json('data.*.code');

    expect($list())->toBe(['FIELD', 'NORTH', 'SALES']);

    departmentCall($tenantWide, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI.'/'.$d['NORTH'].'/move', ['parent_id' => $d['SUPPORT']])->assertOk();

    expect($list())->toBe(['SALES']);
})->group('auth', 'tenant', 'scope');

it('deletes an empty department softly and frees its code', function () {
    $world = ScopeFixtures::world();
    $d = $world['dept'];
    $empty = Fx::department($world['tenant'], 'EMPTY', $d['HQ']);
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$empty)->assertNoContent();

    expect(Fx::db()->table('departments')->where('id', $empty)->value('deleted_at'))->not->toBeNull()
        ->and(departmentCall($token, $world['tenant'], 'GET', DEPARTMENT_WRITE_URI.'?per_page=100')->json('data.*.code'))->not->toContain('EMPTY');
    $audit = Fx::db()->table('audit_logs')->where('action', 'department.deleted')->firstOrFail();
    expect($audit->resource_id)->toBe($empty)
        ->and(json_decode($audit->old_values, true))->toEqual(['name' => 'Dept EMPTY', 'code' => 'EMPTY', 'parent_id' => $d['HQ']]);

    departmentCall($token, $world['tenant'], 'POST', DEPARTMENT_WRITE_URI, ['name' => 'Empty again', 'code' => 'EMPTY', 'parent_id' => $d['HQ']])->assertCreated();
})->group('auth', 'tenant');

it('refuses to delete a department with live children, and lets it go once they are deleted', function () {
    $world = ScopeFixtures::world();
    $d = $world['dept'];
    $parent = Fx::department($world['tenant'], 'PARENT', $d['HQ']);
    $child = Fx::department($world['tenant'], 'CHILD', $parent);
    $token = departmentWriter($world, 'E-hq', 'TENANT');

    departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$parent)
        ->assertStatus(409)->assertJsonPath('error.code', 'department_has_children');
    expect(Fx::db()->table('departments')->where('id', $parent)->value('deleted_at'))->toBeNull()
        ->and(Fx::db()->table('audit_logs')->where('action', 'department.deleted')->count())->toBe(0);

    departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$child)->assertNoContent();
    departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$parent)->assertNoContent();
})->group('auth', 'tenant');

it('refuses to delete a department with employees, but not one whose employees are deleted', function () {
    $world = ScopeFixtures::world();
    $d = $world['dept'];
    $token = departmentWriter($world, 'E-hq', 'TENANT');
    $department = Fx::department($world['tenant'], 'LONELY', $d['HQ']);
    $employee = Fx::employee($world['tenant'], 'E-lonely', $department);

    departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$department)
        ->assertStatus(409)->assertJsonPath('error.code', 'department_has_employees');
    expect(Fx::db()->table('departments')->where('id', $department)->value('deleted_at'))->toBeNull();

    Fx::db()->table('employees')->where('id', $employee)->update(['deleted_at' => now()]);
    departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$department)->assertNoContent();
})->group('auth', 'tenant');

it('answers 403 for a department outside the scope when deleting', function () {
    $world = ScopeFixtures::world();
    $inside = Fx::department($world['tenant'], 'INSIDE', $world['dept']['NORTH']);
    $outside = Fx::department($world['tenant'], 'OUTSIDE', $world['dept']['SUPPORT']);
    $token = departmentWriter($world, 'E-sales1', 'DEPARTMENT');

    departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$outside)
        ->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$inside)->assertNoContent();
    expect(Fx::db()->table('departments')->where('id', $outside)->value('deleted_at'))->toBeNull();
})->group('auth', 'tenant');

it('answers 404 when deleting a department that is unknown, already deleted or foreign', function () {
    $world = ScopeFixtures::world();
    $token = departmentWriter($world, 'E-hq', 'TENANT');
    $foreign = Fx::department(Fx::tenant(), 'THEIRS');
    $empty = Fx::department($world['tenant'], 'EMPTY', $world['dept']['HQ']);

    departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$empty)->assertNoContent();
    foreach ([$empty, (string) Str::uuid(), $foreign] as $id) {
        departmentCall($token, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$id)->assertNotFound();
    }
    expect(Fx::db()->table('departments')->where('id', $foreign)->value('deleted_at'))->toBeNull();
})->group('auth', 'tenant');

it('refuses someone without department.delete when deleting', function () {
    $world = ScopeFixtures::world();
    $viewer = ScopeFixtures::token(ScopeFixtures::person($world['tenant'], $world['emp']['E-hq'], ['department.view' => 'TENANT', 'department.update' => 'TENANT']));

    departmentCall($viewer, $world['tenant'], 'DELETE', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'])->assertForbidden();
    Http::send('DELETE', DEPARTMENT_WRITE_URI.'/'.$world['dept']['SUPPORT'], ['X-Tenant-ID' => $world['tenant']])->assertUnauthorized();
})->group('auth', 'tenant', 'sec');
