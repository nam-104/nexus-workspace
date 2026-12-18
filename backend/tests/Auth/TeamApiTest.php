<?php

use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P2-04, step 4.4: /teams and the people in them. Every case runs through the HTTP API, as a person with a phone
// token, so the middleware, the request validation and the scope checks all count.

const TEAMS_URI = '/api/v1/teams';

const TEAM_PERMISSIONS = ['team.view', 'team.create', 'team.update', 'team.delete', 'team.manage_members'];

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function teamApiCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * A person of the world with a phone token. $scope is given to every team.* permission that offers it (create and
 * delete take DEPARTMENT instead of TEAM), or $grants as they are.
 *
 * @param  array{tenant: string, dept: array<string, string>, emp: array<string, string>}  $world
 * @param  array<string, string>|null  $grants
 */
function teamApiActor(array $world, ?string $own, ?string $scope, ?array $grants = null): string
{
    $grants ??= $scope === null ? [] : [
        'team.view' => $scope,
        'team.create' => $scope === 'TEAM' ? 'DEPARTMENT' : $scope,
        'team.update' => $scope,
        'team.delete' => $scope === 'TEAM' ? 'DEPARTMENT' : $scope,
        'team.manage_members' => $scope,
    ];

    return ScopeFixtures::token(ScopeFixtures::person($world['tenant'], $own === null ? null : $world['emp'][$own], $grants));
}

/**
 * A world with a team in SALES (E-sales1 and E-field in it) and one in SUPPORT (E-support in it).
 *
 * @return array{tenant: string, dept: array<string, string>, emp: array<string, string>, team: array<string, string>}
 */
function teamApiWorld(): array
{
    $world = ScopeFixtures::world();
    $world['team'] = [
        'sales' => Fx::team($world['tenant'], $world['dept']['SALES'], 'Sales team'),
        'support' => Fx::team($world['tenant'], $world['dept']['SUPPORT'], 'Support team'),
    ];
    Fx::teamMember($world['tenant'], $world['team']['sales'], $world['emp']['E-sales1']);
    Fx::teamMember($world['tenant'], $world['team']['sales'], $world['emp']['E-field']);
    Fx::teamMember($world['tenant'], $world['team']['support'], $world['emp']['E-support']);

    return $world;
}

const TEAM_MISSING = '0198a1c2-0000-7000-8000-0000000000ff';

// --- Create ----------------------------------------------------------------------------------------------------

it('creates a team in a department, with an audit entry', function () {
    $world = ScopeFixtures::world();
    $token = teamApiActor($world, 'E-hq', 'TENANT');

    $response = teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI, ['name' => 'Backend', 'department_id' => $world['dept']['SALES']])->assertCreated();

    expect(array_keys($response->json('data')))->toBe(['id', 'department_id', 'name', 'created_at'])
        ->and($response->json('data.department_id'))->toBe($world['dept']['SALES'])
        ->and(Fx::db()->table('teams')->where('id', $response->json('data.id'))->where('tenant_id', $world['tenant'])->exists())->toBeTrue();

    $audit = Fx::db()->table('audit_logs')->where('action', 'team.created')->firstOrFail();
    expect($audit->resource_type)->toBe('team')
        ->and($audit->resource_id)->toBe($response->json('data.id'))
        ->and(json_decode($audit->new_values, true))->toEqual(['name' => 'Backend', 'department_id' => $world['dept']['SALES']]);
})->group('auth', 'tenant');

it('makes a team in the department of the caller and below for DEPARTMENT scope, and refuses anywhere else', function (string $department, int $status) {
    $world = ScopeFixtures::world();
    $token = teamApiActor($world, 'E-sales1', 'DEPARTMENT');

    teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI, ['name' => 'New', 'department_id' => $world['dept'][$department]])->assertStatus($status);
    expect(Fx::db()->table('teams')->where('name', 'New')->exists())->toBe($status === 201);
})->with([
    'their own department' => ['SALES', 201],
    'a department below' => ['NORTH', 201],
    'a sibling' => ['SUPPORT', 403],
    'the root above' => ['HQ', 403],
])->group('auth', 'tenant');

it('answers 422 team_department_not_found for a missing, soft-deleted or foreign department', function () {
    $world = ScopeFixtures::world();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $gone = Fx::department($world['tenant'], 'GONE');
    Fx::db()->table('departments')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::department(Fx::tenant(), 'FOREIGN');

    foreach ([TEAM_MISSING, $gone, $foreign] as $department) {
        teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI, ['name' => 'X', 'department_id' => $department])
            ->assertUnprocessable()->assertJsonPath('error.code', 'team_department_not_found');
    }
    expect(Fx::db()->table('teams')->count())->toBe(0);
})->group('auth', 'tenant');

it('answers 409 team_name_taken for a live name of the department, whatever the letter case, and lets a free one through', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $create = fn (string $name, string $department) => teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI, ['name' => $name, 'department_id' => $world['dept'][$department]]);

    $create('SALES TEAM', 'SALES')->assertStatus(409)->assertJsonPath('error.code', 'team_name_taken');
    $create('Sales team', 'SUPPORT')->assertCreated(); // another department: the name is free there

    // A soft-deleted team frees its name.
    Fx::db()->table('teams')->where('id', $world['team']['support'])->update(['deleted_at' => now()]);
    $create('Support team', 'SUPPORT')->assertCreated();
})->group('auth', 'tenant');

it('allows the same name in another workspace', function () {
    $world = teamApiWorld();
    $other = ScopeFixtures::world();
    $token = teamApiActor($other, 'E-hq', 'TENANT');

    teamApiCall($token, $other['tenant'], 'POST', TEAMS_URI, ['name' => 'Sales team', 'department_id' => $other['dept']['SALES']])->assertCreated();
    expect(Fx::db()->table('teams')->where('name', 'Sales team')->count())->toBe(2)
        ->and($world['tenant'])->not->toBe($other['tenant']);
})->group('auth', 'tenant');

it('refuses bad input with validation_failed, creating nothing', function (array $body) {
    $world = ScopeFixtures::world();
    $token = teamApiActor($world, 'E-hq', 'TENANT');

    teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI, $body + ['department_id' => $world['dept']['SALES']])
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    expect(Fx::db()->table('teams')->count())->toBe(0);
})->with([
    'no name' => [['name' => '']],
    'name too long' => [['name' => str_repeat('a', 256)]],
    'control character in the name' => [['name' => "bad\x07name"]],
    'name not a string' => [['name' => ['x']]],
    'department not a uuid' => [['name' => 'X', 'department_id' => 'sales']],
])->group('auth', 'tenant');

it('requires department_id', function () {
    $world = ScopeFixtures::world();
    $token = teamApiActor($world, 'E-hq', 'TENANT');

    teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI, ['name' => 'X'])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
})->group('auth', 'tenant');

it('refuses someone without team.create, someone not signed in and an integration token', function () {
    $world = ScopeFixtures::world();
    $body = ['name' => 'X', 'department_id' => $world['dept']['SALES']];
    $stranger = teamApiActor($world, 'E-hq', null);

    teamApiCall($stranger, $world['tenant'], 'POST', TEAMS_URI, $body)->assertForbidden();
    Http::send('POST', TEAMS_URI, ['X-Tenant-ID' => $world['tenant']], $body)->assertUnauthorized();
    expect(Fx::db()->table('teams')->count())->toBe(0);
})->group('auth', 'tenant', 'sec');

it('does not let a client set the workspace, the id or the deletion of a team it creates', function () {
    $world = ScopeFixtures::world();
    $other = Fx::tenant();
    $token = teamApiActor($world, 'E-hq', 'TENANT');

    $response = teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI, [
        'name' => 'Sneaky', 'department_id' => $world['dept']['SALES'],
        'tenant_id' => $other, 'id' => TEAM_MISSING, 'deleted_at' => now()->toIso8601String(),
    ])->assertCreated();

    $row = Fx::db()->table('teams')->where('name', 'Sneaky')->sole();
    expect($row->tenant_id)->toBe($world['tenant'])
        ->and($row->id)->toBe($response->json('data.id'))
        ->and($row->id)->not->toBe(TEAM_MISSING)
        ->and($row->deleted_at)->toBeNull();
})->group('auth', 'tenant', 'sec');

// --- List ------------------------------------------------------------------------------------------------------

it('lists the teams the scope reaches, with the right total', function (?string $own, ?string $scope, array $names) {
    $world = teamApiWorld();
    $token = teamApiActor($world, $own, $scope, $scope === null ? [] : ['team.view' => $scope]);

    $list = teamApiCall($token, $world['tenant'], 'GET', TEAMS_URI.'?per_page=100');
    if ($scope === null) {
        $list->assertForbidden();

        return;
    }

    $list->assertOk();
    expect($list->json('data.*.name'))->toBe($names)
        ->and($list->json('meta.total'))->toBe(count($names));
})->with([
    'TENANT' => ['E-hq', 'TENANT', ['Sales team', 'Support team']],
    'DEPARTMENT of the department the team is in' => ['E-sales1', 'DEPARTMENT', ['Sales team']],
    'DEPARTMENT above the team' => ['E-hq', 'DEPARTMENT', ['Sales team', 'Support team']],
    'TEAM: the teams the person is in' => ['E-support', 'TEAM', ['Support team']],
    'TEAM, in a team of another department' => ['E-field', 'TEAM', ['Sales team']],
    'TEAM, in no team' => ['E-north', 'TEAM', []],
    'TEAM, no employee' => [null, 'TEAM', []],
    'no permission' => ['E-hq', null, []],
])->group('auth', 'scope', 'tenant');

it('narrows by department and by name, never beyond the scope', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-support', 'TEAM', ['team.view' => 'TEAM']);
    $all = teamApiActor($world, 'E-hq', 'TENANT', ['team.view' => 'TENANT']);

    expect(teamApiCall($all, $world['tenant'], 'GET', TEAMS_URI.'?filter[department_id]='.$world['dept']['SALES'])->assertOk()->json('data.*.name'))->toBe(['Sales team'])
        ->and(teamApiCall($all, $world['tenant'], 'GET', TEAMS_URI.'?filter[name]=Support team')->assertOk()->json('data.*.name'))->toBe(['Support team'])
        // The filter asks for the sales team, which this person does not reach.
        ->and(teamApiCall($token, $world['tenant'], 'GET', TEAMS_URI.'?filter[department_id]='.$world['dept']['SALES'])->assertOk()->json('data'))->toBe([]);
})->group('auth', 'scope', 'tenant');

it('sorts the teams and refuses a field outside the whitelist', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT', ['team.view' => 'TENANT']);

    expect(teamApiCall($token, $world['tenant'], 'GET', TEAMS_URI.'?sort=-name')->assertOk()->json('data.*.name'))->toBe(['Support team', 'Sales team']);
    teamApiCall($token, $world['tenant'], 'GET', TEAMS_URI.'?sort=department_id')->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    teamApiCall($token, $world['tenant'], 'GET', TEAMS_URI.'?filter[department_id]=nope')->assertUnprocessable();
})->group('auth', 'scope', 'tenant');

it('shows the teams of the own workspace only', function () {
    $world = teamApiWorld();
    $other = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT', ['team.view' => 'TENANT']);

    $ids = teamApiCall($token, $world['tenant'], 'GET', TEAMS_URI)->assertOk()->json('data.*.id');

    expect($ids)->toEqualCanonicalizing(array_values($world['team']))
        ->and(array_intersect($ids, array_values($other['team'])))->toBe([]);
})->group('auth', 'tenant', 'sec');

// --- Rename ----------------------------------------------------------------------------------------------------

it('renames a team, changes nothing else, and audits the change', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');

    $response = teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$world['team']['sales'], ['name' => 'Revenue team'])->assertOk();

    expect($response->json('data.name'))->toBe('Revenue team')
        ->and($response->json('data.department_id'))->toBe($world['dept']['SALES']);
    $audit = Fx::db()->table('audit_logs')->where('action', 'team.updated')->firstOrFail();
    expect(json_decode($audit->old_values, true))->toEqual(['name' => 'Sales team'])
        ->and(json_decode($audit->new_values, true))->toEqual(['name' => 'Revenue team']);

    // The same name again writes nothing.
    teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$world['team']['sales'], ['name' => 'Revenue team'])->assertOk();
    expect(Fx::db()->table('audit_logs')->where('action', 'team.updated')->count())->toBe(1);
})->group('auth', 'tenant');

it('never moves a team to another department, whatever the body says', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');

    teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$world['team']['sales'], ['name' => 'Sales team', 'department_id' => $world['dept']['SUPPORT']])->assertOk();

    expect(Fx::db()->table('teams')->where('id', $world['team']['sales'])->value('department_id'))->toBe($world['dept']['SALES']);
})->group('auth', 'tenant', 'sec');

it('answers 409 when the new name belongs to another live team of the department, and lets a team keep its own name', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $second = Fx::team($world['tenant'], $world['dept']['SALES'], 'Other');

    teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$second, ['name' => 'sales TEAM'])->assertStatus(409)->assertJsonPath('error.code', 'team_name_taken');
    teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$world['team']['sales'], ['name' => 'SALES TEAM'])->assertOk();
})->group('auth', 'tenant');

it('lets someone with team.update at TEAM rename the teams they are in, and no other', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-sales1', null, ['team.update' => 'TEAM']);

    teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$world['team']['sales'], ['name' => 'Mine'])->assertOk();
    teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$world['team']['support'], ['name' => 'Not mine'])->assertForbidden();

    expect(Fx::db()->table('teams')->where('id', $world['team']['support'])->value('name'))->toBe('Support team');
})->group('auth', 'scope', 'tenant');

it('answers 403 for a team outside the DEPARTMENT scope, 404 for one that is unknown, deleted or foreign, and 422 for no name', function () {
    $world = teamApiWorld();
    $foreignTenant = Fx::tenant();
    $foreign = Fx::team($foreignTenant, Fx::department($foreignTenant, 'F'), 'Foreign');
    $token = teamApiActor($world, 'E-sales1', 'DEPARTMENT');
    Fx::db()->table('teams')->where('id', $world['team']['support'])->update(['deleted_at' => now()]);

    teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$world['team']['sales'], [])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    foreach ([TEAM_MISSING, $world['team']['support'], $foreign] as $team) {
        teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$team, ['name' => 'X'])->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }

    $other = Fx::team($world['tenant'], $world['dept']['HQ'], 'HQ team');
    teamApiCall($token, $world['tenant'], 'PATCH', TEAMS_URI.'/'.$other, ['name' => 'X'])->assertForbidden();
})->group('auth', 'tenant', 'sec');

// --- Delete ----------------------------------------------------------------------------------------------------

it('deletes an empty team softly and frees its name, with an audit entry', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $empty = Fx::team($world['tenant'], $world['dept']['SALES'], 'Empty');

    teamApiCall($token, $world['tenant'], 'DELETE', TEAMS_URI.'/'.$empty)->assertNoContent();

    expect(Fx::db()->table('teams')->where('id', $empty)->value('deleted_at'))->not->toBeNull()
        ->and(Fx::db()->table('audit_logs')->where('action', 'team.deleted')->where('resource_id', $empty)->exists())->toBeTrue();
    teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI, ['name' => 'Empty', 'department_id' => $world['dept']['SALES']])->assertCreated();
    teamApiCall($token, $world['tenant'], 'DELETE', TEAMS_URI.'/'.$empty)->assertNotFound();
})->group('auth', 'tenant');

it('refuses to delete a team with people in it, and lets it go once they are out', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $uri = TEAMS_URI.'/'.$world['team']['support'];

    teamApiCall($token, $world['tenant'], 'DELETE', $uri)->assertStatus(409)->assertJsonPath('error.code', 'team_has_members');
    expect(Fx::db()->table('teams')->where('id', $world['team']['support'])->value('deleted_at'))->toBeNull();

    teamApiCall($token, $world['tenant'], 'DELETE', $uri.'/members/'.$world['emp']['E-support'])->assertNoContent();
    teamApiCall($token, $world['tenant'], 'DELETE', $uri)->assertNoContent();
})->group('auth', 'tenant');

it('lets a team go that only has employees who were deleted, the same people the member list shows', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $uri = TEAMS_URI.'/'.$world['team']['support'];
    Fx::db()->table('employees')->where('id', $world['emp']['E-support'])->update(['deleted_at' => now()]);

    expect(teamApiCall($token, $world['tenant'], 'GET', $uri.'/members')->assertOk()->json('data'))->toBe([]);
    teamApiCall($token, $world['tenant'], 'DELETE', $uri)->assertNoContent();

    expect(Fx::db()->table('teams')->where('id', $world['team']['support'])->value('deleted_at'))->not->toBeNull();
})->group('auth', 'tenant');

it('answers 403 when deleting a team outside the DEPARTMENT scope, and deletes one inside it', function () {
    $world = teamApiWorld();
    $department = teamApiActor($world, 'E-sales1', null, ['team.delete' => 'DEPARTMENT']);
    $beside = Fx::team($world['tenant'], $world['dept']['SUPPORT'], 'Empty');
    $below = Fx::team($world['tenant'], $world['dept']['NORTH'], 'Empty');

    teamApiCall($department, $world['tenant'], 'DELETE', TEAMS_URI.'/'.$beside)->assertForbidden();
    teamApiCall($department, $world['tenant'], 'DELETE', TEAMS_URI.'/'.$below)->assertNoContent();

    expect(Fx::db()->table('teams')->where('id', $beside)->value('deleted_at'))->toBeNull()
        ->and(Fx::db()->table('teams')->where('id', $below)->value('deleted_at'))->not->toBeNull();
})->group('auth', 'scope', 'tenant');

it('refuses someone without team.delete', function () {
    $world = teamApiWorld();
    $stranger = teamApiActor($world, 'E-hq', null);

    teamApiCall($stranger, $world['tenant'], 'DELETE', TEAMS_URI.'/'.$world['team']['sales'])->assertForbidden();
    Http::send('DELETE', TEAMS_URI.'/'.$world['team']['sales'], ['X-Tenant-ID' => $world['tenant']])->assertUnauthorized();
})->group('auth', 'tenant', 'sec');

// --- People in a team ------------------------------------------------------------------------------------------

it('puts an employee of any department in a team, with an audit entry', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');

    $response = teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI.'/'.$world['team']['sales'].'/members', ['employee_id' => $world['emp']['E-support']])->assertCreated();

    expect(array_keys($response->json('data')))->toBe(['team_id', 'employee_id', 'created_at'])
        ->and($response->json('data.employee_id'))->toBe($world['emp']['E-support'])
        ->and(Fx::db()->table('team_members')->where('team_id', $world['team']['sales'])->where('employee_id', $world['emp']['E-support'])->where('tenant_id', $world['tenant'])->exists())->toBeTrue();
    $audit = Fx::db()->table('audit_logs')->where('action', 'team.member_added')->firstOrFail();
    expect($audit->resource_id)->toBe($world['team']['sales'])
        ->and(json_decode($audit->new_values, true))->toEqual(['employee_id' => $world['emp']['E-support']]);
})->group('auth', 'tenant');

it('answers 409 for an employee already in the team, and 422 for one that does not exist, was deleted or is foreign', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $uri = TEAMS_URI.'/'.$world['team']['sales'].'/members';
    $gone = Fx::employee($world['tenant'], 'gone');
    Fx::db()->table('employees')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::employee(Fx::tenant(), 'foreign');

    teamApiCall($token, $world['tenant'], 'POST', $uri, ['employee_id' => $world['emp']['E-sales1']])->assertStatus(409)->assertJsonPath('error.code', 'team_member_exists');
    foreach ([TEAM_MISSING, $gone, $foreign] as $employee) {
        teamApiCall($token, $world['tenant'], 'POST', $uri, ['employee_id' => $employee])->assertUnprocessable()->assertJsonPath('error.code', 'team_employee_not_found');
    }
    teamApiCall($token, $world['tenant'], 'POST', $uri, ['employee_id' => 'nope'])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    teamApiCall($token, $world['tenant'], 'POST', $uri, [])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

    expect(Fx::db()->table('team_members')->where('team_id', $world['team']['sales'])->count())->toBe(2);
})->group('auth', 'tenant');

it('takes an employee out of a team, with an audit entry, and answers 404 for one who is not in it', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $uri = TEAMS_URI.'/'.$world['team']['sales'].'/members/';

    teamApiCall($token, $world['tenant'], 'DELETE', $uri.$world['emp']['E-field'])->assertNoContent();

    expect(Fx::db()->table('team_members')->where('team_id', $world['team']['sales'])->pluck('employee_id')->all())->toBe([$world['emp']['E-sales1']])
        ->and(Fx::db()->table('audit_logs')->where('action', 'team.member_removed')->exists())->toBeTrue();
    teamApiCall($token, $world['tenant'], 'DELETE', $uri.$world['emp']['E-field'])->assertNotFound()->assertJsonPath('error.code', 'not_found');
    teamApiCall($token, $world['tenant'], 'DELETE', $uri.TEAM_MISSING)->assertNotFound();
})->group('auth', 'tenant');

it('lists the people in a team, leaving out an employee who was deleted, and pages them', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $uri = TEAMS_URI.'/'.$world['team']['sales'].'/members';

    $all = teamApiCall($token, $world['tenant'], 'GET', $uri)->assertOk();
    expect(array_keys($all->json('data.0')))->toBe(['team_id', 'employee_id', 'created_at'])
        ->and($all->json('data.*.employee_id'))->toEqualCanonicalizing([$world['emp']['E-sales1'], $world['emp']['E-field']])
        ->and($all->json('meta.total'))->toBe(2);

    Fx::db()->table('employees')->where('id', $world['emp']['E-field'])->update(['deleted_at' => now()]);
    $left = teamApiCall($token, $world['tenant'], 'GET', $uri.'?per_page=1')->assertOk();
    expect($left->json('data.*.employee_id'))->toBe([$world['emp']['E-sales1']])
        ->and($left->json('meta.total'))->toBe(1);

    teamApiCall($token, $world['tenant'], 'GET', $uri.'?sort=team_id')->assertUnprocessable();
})->group('auth', 'tenant');

it('keeps the people of a team from whoever does not reach the team', function () {
    $world = teamApiWorld();
    $supporter = teamApiActor($world, 'E-support', null, ['team.view' => 'TEAM', 'team.manage_members' => 'TEAM']);
    $sales = TEAMS_URI.'/'.$world['team']['sales'].'/members';

    teamApiCall($supporter, $world['tenant'], 'GET', $sales)->assertForbidden();
    teamApiCall($supporter, $world['tenant'], 'POST', $sales, ['employee_id' => $world['emp']['E-support']])->assertForbidden();
    teamApiCall($supporter, $world['tenant'], 'DELETE', $sales.'/'.$world['emp']['E-field'])->assertForbidden();
    teamApiCall($supporter, $world['tenant'], 'GET', TEAMS_URI.'/'.$world['team']['support'].'/members')->assertOk();

    expect(Fx::db()->table('team_members')->where('team_id', $world['team']['sales'])->count())->toBe(2);
})->group('auth', 'scope', 'tenant', 'sec');

it('answers 404 for the people of a team that is unknown, deleted or foreign', function () {
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $foreignTenant = Fx::tenant();
    $foreign = Fx::team($foreignTenant, Fx::department($foreignTenant, 'F'), 'Foreign');
    Fx::db()->table('teams')->where('id', $world['team']['support'])->update(['deleted_at' => now()]);

    foreach ([TEAM_MISSING, $world['team']['support'], $foreign] as $team) {
        teamApiCall($token, $world['tenant'], 'GET', TEAMS_URI."/{$team}/members")->assertNotFound();
        teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI."/{$team}/members", ['employee_id' => $world['emp']['E-hq']])->assertNotFound();
        teamApiCall($token, $world['tenant'], 'DELETE', TEAMS_URI."/{$team}/members/".$world['emp']['E-hq'])->assertNotFound();
    }
})->group('auth', 'tenant', 'sec');

it('refuses someone without team.manage_members, someone not signed in', function () {
    $world = teamApiWorld();
    $viewer = teamApiActor($world, 'E-hq', null, ['team.view' => 'TENANT']);
    $uri = TEAMS_URI.'/'.$world['team']['sales'].'/members';

    teamApiCall($viewer, $world['tenant'], 'GET', $uri)->assertOk();
    teamApiCall($viewer, $world['tenant'], 'POST', $uri, ['employee_id' => $world['emp']['E-hq']])->assertForbidden();
    teamApiCall($viewer, $world['tenant'], 'DELETE', $uri.'/'.$world['emp']['E-field'])->assertForbidden();
    Http::send('GET', $uri, ['X-Tenant-ID' => $world['tenant']])->assertUnauthorized();
})->group('auth', 'tenant', 'sec');

// --- What a team gives, and what a department keeps ------------------------------------------------------------

it('changes at once what a person with the TEAM scope sees, when they are put in a team or taken out', function () {
    $world = teamApiWorld();
    $manager = teamApiActor($world, 'E-hq', 'TENANT');
    $viewer = teamApiActor($world, 'E-support', null, ['employee.view' => 'TEAM']);
    $codes = fn () => teamApiCall($viewer, $world['tenant'], 'GET', '/api/v1/employees?per_page=100')->assertOk()->json('data.*.employee_code');

    expect($codes())->toBe(['E-support']);

    teamApiCall($manager, $world['tenant'], 'POST', TEAMS_URI.'/'.$world['team']['support'].'/members', ['employee_id' => $world['emp']['E-north']])->assertCreated();
    expect($codes())->toEqualCanonicalizing(['E-support', 'E-north']);

    teamApiCall($manager, $world['tenant'], 'DELETE', TEAMS_URI.'/'.$world['team']['support'].'/members/'.$world['emp']['E-north'])->assertNoContent();
    expect($codes())->toBe(['E-support']);
})->group('auth', 'scope', 'tenant');

it('refuses to delete a department that still has a team, and lets it go once the team is deleted', function () {
    $world = teamApiWorld();
    $token = ScopeFixtures::token(ScopeFixtures::person($world['tenant'], $world['emp']['E-hq'], ['department.delete' => 'TENANT', 'team.delete' => 'TENANT', 'team.manage_members' => 'TENANT']));
    $empty = Fx::department($world['tenant'], 'EMPTY');
    $team = Fx::team($world['tenant'], $empty, 'Lonely');

    teamApiCall($token, $world['tenant'], 'DELETE', "/api/v1/departments/{$empty}")->assertStatus(409)->assertJsonPath('error.code', 'department_has_teams');
    expect(Fx::db()->table('departments')->where('id', $empty)->value('deleted_at'))->toBeNull();

    teamApiCall($token, $world['tenant'], 'DELETE', TEAMS_URI.'/'.$team)->assertNoContent();
    teamApiCall($token, $world['tenant'], 'DELETE', "/api/v1/departments/{$empty}")->assertNoContent();
    expect(Fx::db()->table('departments')->where('id', $empty)->value('deleted_at'))->not->toBeNull();
})->group('auth', 'tenant');

it('does not let a team be made in a department that was deleted', function () {
    $world = ScopeFixtures::world();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    Fx::db()->table('departments')->where('id', $world['dept']['SUPPORT'])->update(['deleted_at' => now()]);

    teamApiCall($token, $world['tenant'], 'POST', TEAMS_URI, ['name' => 'Late', 'department_id' => $world['dept']['SUPPORT']])->assertUnprocessable();
})->group('auth', 'tenant');

// --- Queries ----------------------------------------------------------------------------------------------------

it('reads the team list and the people of a team with a constant number of queries', function () {
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    $world = teamApiWorld();
    $token = teamApiActor($world, 'E-hq', 'TENANT');
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $queries = function (string $uri) use ($token, $world, &$log): array {
        $before = count($log);
        teamApiCall($token, $world['tenant'], 'GET', $uri.'?per_page=100')->assertOk();

        return array_slice($log, $before);
    };
    $lists = [TEAMS_URI, TEAMS_URI.'/'.$world['team']['sales'].'/members'];

    // The first call of each warms what is cached for the person; the second is the count to compare.
    foreach ($lists as $uri) {
        $queries($uri);
    }
    $few = array_map($queries, $lists);

    foreach (range(1, 30) as $i) {
        $team = Fx::team($world['tenant'], $world['dept']['SALES'], "More {$i}");
        Fx::teamMember($world['tenant'], $world['team']['sales'], Fx::employee($world['tenant'], "TQ-{$i}", $world['dept']['SALES']));
        Fx::teamMember($world['tenant'], $team, $world['emp']['E-hq']);
    }
    $many = array_map($queries, $lists);
    Carbon::setTestNow();

    expect($many)->toBe($few);
})->group('auth', 'tenant');
