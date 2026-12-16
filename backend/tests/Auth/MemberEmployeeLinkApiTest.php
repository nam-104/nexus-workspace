<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P2-06, step 6.3: PUT and DELETE /api/v1/members/{user}/employee through the HTTP API, as a person with a phone token,
// and what the link does to the data scopes of the member.

/**
 * A workspace of the scope fixtures, a person who may link, and a member waiting to be linked.
 *
 * @param  array<string, string>  $grants  what the person who links holds: permission => scope
 * @return array{tenant: string, emp: array<string, string>, dept: array<string, string>, token: string, user: string, member: string, memberUser: User}
 */
function mlinkWorld(array $grants = ['member.update' => 'TENANT', 'member.view' => 'TENANT', 'employee.view' => 'TENANT'], ?string $actorEmployee = null): array
{
    $world = ScopeFixtures::world();
    $actor = ScopeFixtures::person($world['tenant'], $actorEmployee === null ? null : $world['emp'][$actorEmployee], $grants);
    $memberUser = ScopeFixtures::person($world['tenant'], null, []);

    return [
        'tenant' => $world['tenant'], 'emp' => $world['emp'], 'dept' => $world['dept'],
        'token' => ScopeFixtures::token($actor), 'user' => (string) $actor->id,
        'member' => (string) $memberUser->id, 'memberUser' => $memberUser,
    ];
}

/**
 * @param  array{tenant: string, token: string, member: string}  $world
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function mlinkCall(array $world, string $method, ?string $user, array $body = [], ?string $token = null): TestResponse
{
    $headers = ['X-Tenant-ID' => $world['tenant']] + ($token === null ? ['Authorization' => 'Bearer '.$world['token']] : ($token === '' ? [] : ['Authorization' => 'Bearer '.$token]));

    return Http::send($method, '/api/v1/members/'.($user ?? $world['member']).'/employee', $headers, $body);
}

it('links a member to an employee on both sides and shows it in the member list', function () {
    $w = mlinkWorld();
    $employee = $w['emp']['E-sales1'];

    $response = mlinkCall($w, 'PUT', null, ['employee_id' => $employee])->assertOk();

    expect($response->json('data'))->toBe(['user_id' => $w['member'], 'employee_id' => $employee])
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $w['member'])->value('employee_id'))->toBe($employee)
        ->and(Fx::db()->table('employees')->where('id', $employee)->value('user_id'))->toBe($w['member']);

    $list = Http::send('GET', '/api/v1/members', ['Authorization' => 'Bearer '.$w['token'], 'X-Tenant-ID' => $w['tenant']])->assertOk();
    $row = collect((array) $list->json('data'))->firstWhere('id', $w['member']);
    expect($row['employee_id'])->toBe($employee)
        ->and(collect((array) $list->json('data'))->firstWhere('id', $w['user'])['employee_id'])->toBeNull();
})->group('auth', 'tenant');

it('ends the link, answers 204, and leaves the account, the member and the employee', function () {
    $w = mlinkWorld();
    $employee = $w['emp']['E-sales1'];
    mlinkCall($w, 'PUT', null, ['employee_id' => $employee])->assertOk();

    $response = mlinkCall($w, 'DELETE', null)->assertNoContent();

    expect($response->getContent())->toBe('')
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $w['member'])->whereNull('deleted_at')->value('employee_id'))->toBeNull()
        ->and(Fx::db()->table('employees')->where('id', $employee)->whereNull('deleted_at')->value('user_id'))->toBeNull()
        ->and(Fx::db()->table('users')->where('id', $w['member'])->exists())->toBeTrue()
        // the member can be linked again, to another employee
        ->and(mlinkCall($w, 'PUT', null, ['employee_id' => $w['emp']['E-sales2']])->assertOk()->json('data.employee_id'))->toBe($w['emp']['E-sales2']);
})->group('auth', 'tenant');

it('records who linked and who unlinked, and what', function () {
    $w = mlinkWorld();
    $employee = $w['emp']['E-sales1'];
    mlinkCall($w, 'PUT', null, ['employee_id' => $employee])->assertOk();
    mlinkCall($w, 'DELETE', null)->assertNoContent();

    $logs = Fx::db()->table('audit_logs')->where('tenant_id', $w['tenant'])->whereIn('action', ['member.employee_linked', 'member.employee_unlinked'])->orderBy('created_at')->get();

    expect($logs->pluck('action')->all())->toBe(['member.employee_linked', 'member.employee_unlinked'])
        ->and($logs->pluck('actor_id')->unique()->all())->toBe([$w['user']])
        ->and(json_decode((string) Fx::db()->table('audit_logs')->where('tenant_id', $w['tenant'])->where('action', 'member.employee_linked')->value('new_values'), true))->toEqual(['user_id' => $w['member'], 'employee_id' => $employee])
        ->and(json_decode((string) Fx::db()->table('audit_logs')->where('tenant_id', $w['tenant'])->where('action', 'member.employee_unlinked')->value('old_values'), true))->toEqual(['user_id' => $w['member'], 'employee_id' => $employee]);
})->group('auth', 'tenant');

it('answers 401 to nobody, and 403 to a person without member.update, an integration token, and a person without employee.view', function () {
    $w = mlinkWorld();
    $body = ['employee_id' => $w['emp']['E-sales1']];

    foreach (['PUT', 'DELETE'] as $method) {
        mlinkCall($w, $method, null, $body, '')->assertUnauthorized();
    }

    $noUpdate = ScopeFixtures::token(ScopeFixtures::person($w['tenant'], null, ['member.view' => 'TENANT', 'employee.view' => 'TENANT']));
    foreach (['PUT', 'DELETE'] as $method) {
        mlinkCall($w, $method, null, $body, $noUpdate)->assertForbidden();
    }

    $noView = ScopeFixtures::token(ScopeFixtures::person($w['tenant'], null, ['member.update' => 'TENANT']));
    mlinkCall($w, 'PUT', null, $body, $noView)->assertForbidden();
    // Ending a link does not need to see the employee.
    mlinkCall($w, 'DELETE', null, [], $noView)->assertStatus(409)->assertJsonPath('error.code', 'member_not_linked');

    $integration = Fx::integrationToken($w['tenant'], 'ERP', $w['user'], 'secret').'|secret';
    foreach (['PUT', 'DELETE'] as $method) {
        mlinkCall($w, $method, null, $body, $integration)->assertForbidden();
    }

    expect(Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->whereNotNull('employee_id')->count())->toBe(0);
})->group('auth', 'tenant', 'sec');

it('answers 404 to a person who is not a member of the workspace, before it looks at the body', function () {
    $w = mlinkWorld();
    $stranger = (string) ScopeFixtures::person(Fx::tenant(), null, [])->id;
    $removed = ScopeFixtures::person($w['tenant'], null, []);
    Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $removed->id)->update(['deleted_at' => now()]);

    foreach ([(string) Str::uuid(), $stranger, (string) $removed->id] as $user) {
        mlinkCall($w, 'PUT', $user, ['employee_id' => $w['emp']['E-sales1']])->assertNotFound()->assertJsonPath('error.code', 'not_found');
        mlinkCall($w, 'PUT', $user, [])->assertNotFound();
        mlinkCall($w, 'DELETE', $user)->assertNotFound();
    }

    // A path that is not an id is no route at all.
    Http::send('PUT', '/api/v1/members/not-an-id/employee', ['Authorization' => 'Bearer '.$w['token'], 'X-Tenant-ID' => $w['tenant']], ['employee_id' => $w['emp']['E-sales1']])->assertNotFound();
})->group('auth', 'tenant', 'sec');

it('answers 422 to a body that is not an employee id', function (array $body) {
    $w = mlinkWorld();

    mlinkCall($w, 'PUT', null, $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => ['employee_id']]]]);
})->with([
    'nothing' => [[]],
    'null' => [['employee_id' => null]],
    'not an id' => [['employee_id' => 'E-sales1']],
    'SQL' => [['employee_id' => "' OR '1'='1"]],
    'an array' => [['employee_id' => [(string) Str::uuid()]]],
])->group('auth', 'tenant', 'sec');

it('gives each rule its own code', function () {
    $w = mlinkWorld();
    $employee = $w['emp']['E-sales1'];
    $link = fn (?string $user, string $to) => mlinkCall($w, 'PUT', $user, ['employee_id' => $to]);

    $invited = (string) ScopeFixtures::person($w['tenant'], null, [])->id;
    Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $invited)->update(['status' => 'INVITED']);
    $link($invited, $employee)->assertStatus(409)->assertJsonPath('error.code', 'member_not_active');

    $link(null, $employee)->assertOk();
    $link(null, $w['emp']['E-sales2'])->assertStatus(409)->assertJsonPath('error.code', 'member_already_linked');

    $other = (string) ScopeFixtures::person($w['tenant'], null, [])->id;
    $link($other, $employee)->assertStatus(409)->assertJsonPath('error.code', 'employee_already_linked');

    Fx::db()->table('employees')->where('id', $w['emp']['E-north'])->update(['status' => 'TERMINATED']);
    $link($other, $w['emp']['E-north'])->assertStatus(422)->assertJsonPath('error.code', 'employee_terminated');

    $link($other, (string) Str::uuid())->assertStatus(422)->assertJsonPath('error.code', 'employee_not_found');
    $link($other, Fx::employee(Fx::tenant(), 'E-x'))->assertStatus(422)->assertJsonPath('error.code', 'employee_not_found');

    mlinkCall($w, 'DELETE', $invited)->assertStatus(409)->assertJsonPath('error.code', 'member_not_linked');
})->group('auth', 'tenant');

it('answers an employee outside the scope of whoever links like one that does not exist: same status, same body', function () {
    $w = mlinkWorld(['member.update' => 'TENANT', 'employee.view' => 'DEPARTMENT'], 'E-sales1');

    $outside = mlinkCall($w, 'PUT', null, ['employee_id' => $w['emp']['E-hq']])->assertStatus(422);
    $missing = mlinkCall($w, 'PUT', null, ['employee_id' => (string) Str::uuid()])->assertStatus(422);

    expect($outside->json())->toBe($missing->json())
        ->and($outside->json('error.code'))->toBe('employee_not_found')
        ->and(mlinkCall($w, 'PUT', null, ['employee_id' => $w['emp']['E-sales2']])->assertOk()->json('data.employee_id'))->toBe($w['emp']['E-sales2']);
})->group('auth', 'tenant', 'sec');

it('puts OWN, DEPARTMENT and TEAM to work for a member as soon as they are linked, and takes them away when the link ends', function (string $scope, array $expectedCodes) {
    $w = mlinkWorld();
    $person = ScopeFixtures::person($w['tenant'], null, ['employee.view' => $scope]);
    $team = Fx::team($w['tenant'], $w['dept']['SALES'], 'Alpha');
    Fx::teamMember($w['tenant'], $team, $w['emp']['E-sales1']);
    Fx::teamMember($w['tenant'], $team, $w['emp']['E-north']);
    $visible = function () use ($person, $w): array {
        $ids = Http::send('GET', '/api/v1/employees?per_page=100', ['Authorization' => 'Bearer '.ScopeFixtures::token($person), 'X-Tenant-ID' => $w['tenant']])->assertOk()->json('data.*.id');

        return collect((array) $ids)->map(fn (string $id) => array_search($id, $w['emp'], true))->sort()->values()->all();
    };

    expect($visible())->toBe([]);

    mlinkCall($w, 'PUT', (string) $person->id, ['employee_id' => $w['emp']['E-sales1']])->assertOk();
    expect($visible())->toBe($expectedCodes);

    mlinkCall($w, 'DELETE', (string) $person->id)->assertNoContent();
    expect($visible())->toBe([]);
})->with([
    'OWN' => ['OWN', ['E-sales1']],
    'DEPARTMENT' => ['DEPARTMENT', ['E-field', 'E-north', 'E-sales1', 'E-sales2']],
    'TEAM' => ['TEAM', ['E-north', 'E-sales1']],
])->group('auth', 'tenant');
