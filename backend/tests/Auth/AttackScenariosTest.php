<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Support\Csv\CsvLimits;
use App\Shared\Support\Csv\CsvReader;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\ThrowawayDisk;

// Task P1-16 (step 16.2): the attacks of the Gate, played over real HTTP by a signed-in member of one workspace
// against another: a forged tenant header, ids of another workspace in a body, SQL in the header and in list
// parameters, and fields a client must not be able to set. Sign-in brute force is covered in CookieLoginTest and
// BearerTokenTest (per account and address, per address, other addresses unaffected).

const ATTACK_SECRET = 'attack-secret-name';

/**
 * The attacker: owner of workspace A. Workspace B belongs to someone else and holds a role, a member and a token.
 *
 * @return array{attacker: User, a: string, b: string, headers: array<string, string>, bRole: string, bMember: User, aMember: User}
 */
function attackWorld(): array
{
    $a = Fx::tenant();
    $attacker = ScopeFixtures::person($a, null, []);
    Fx::db()->table('tenant_users')->where('tenant_id', $a)->where('user_id', $attacker->id)->update(['is_owner' => true]);
    $aMember = ScopeFixtures::person($a, null, []);

    $b = Fx::tenant();
    $bMember = ScopeFixtures::person($b, null, []);
    $bRole = Fx::role($b, 'attack_b_role');
    Fx::db()->table('roles')->where('id', $bRole)->update(['name' => ATTACK_SECRET]);
    Fx::db()->table('user_roles')->insert(['tenant_id' => $b, 'user_id' => $bMember->id, 'role_id' => $bRole]);
    Fx::integrationToken($b, ATTACK_SECRET);

    return [
        'attacker' => $attacker, 'a' => $a, 'b' => $b, 'bRole' => $bRole, 'bMember' => $bMember, 'aMember' => $aMember,
        'headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($attacker), 'X-Tenant-ID' => $a],
    ];
}

/**
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function attack(string $method, string $uri, array $headers, array $body = []): TestResponse
{
    return Http::send($method, $uri, $headers, $body);
}

/** @return list<string> rows of the data that must never change by an attack, per table, as JSON */
function attackFingerprint(): array
{
    $rows = [];
    foreach (['tenants', 'roles', 'role_permissions', 'user_roles', 'tenant_users', 'personal_access_tokens', 'users'] as $table) {
        $rows[] = $table.':'.Fx::db()->table($table)->count();
    }

    return $rows;
}

it('refuses a tenant header of a workspace the caller is not a member of, on every route that reads tenant data', function (string $uri) {
    $world = attackWorld();
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];

    $response = attack('GET', $uri, $forged);

    $response->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
    expect(json_encode($response->json()))->not->toContain(ATTACK_SECRET);
})->with(['/api/v1/members', '/api/v1/roles', '/api/v1/audit-logs', '/api/v1/integration-tokens', '/api/v1/me/permissions', '/api/v1/departments', '/api/v1/teams', '/api/v1/invitations', '/api/v1/employees', '/api/v1/project-workspaces', '/api/v1/projects', '/api/v1/tasks'])->group('sec', 'tenant');

it('refuses a forged tenant header for a write too, and writes nothing', function () {
    $world = attackWorld();
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
    $before = attackFingerprint();

    attack('POST', '/api/v1/roles', $forged, ['name' => 'Planted', 'code' => 'planted'])->assertForbidden();
    attack('POST', '/api/v1/integration-tokens', $forged, ['name' => 'Planted', 'abilities' => ['*']])->assertForbidden();
    attack('PUT', "/api/v1/members/{$world['bMember']->id}/roles", $forged, ['roles' => []])->assertForbidden();

    expect(attackFingerprint())->toBe($before);
});

it('does not take a role of another workspace in the body of a request', function () {
    $world = attackWorld();
    $before = Fx::db()->table('user_roles')->where('user_id', $world['aMember']->id)->count();

    $response = attack('PUT', "/api/v1/members/{$world['aMember']->id}/roles", $world['headers'], ['roles' => [$world['bRole']]]);

    expect($response->status())->toBeIn([404, 422]);
    expect(json_encode($response->json()))->not->toContain(ATTACK_SECRET);
    expect(Fx::db()->table('user_roles')->where('user_id', $world['aMember']->id)->count())->toBe($before);
    expect(Fx::db()->table('user_roles')->where('role_id', $world['bRole'])->count())->toBe(1);
});

it('does not let a client set the workspace, the id or the system flag of a role it creates', function () {
    $world = attackWorld();
    $id = (string) Str::uuid();

    $response = attack('POST', '/api/v1/roles', $world['headers'], [
        'name' => 'Sneaky', 'code' => 'sneaky', 'id' => $id, 'tenant_id' => $world['b'], 'is_system' => true,
    ]);

    $response->assertCreated();
    $row = Fx::db()->table('roles')->where('code', 'sneaky')->sole();
    expect($row->tenant_id)->toBe($world['a'])
        ->and($row->id)->not->toBe($id)
        ->and((bool) $row->is_system)->toBeFalse();
    expect(Fx::db()->table('roles')->where('tenant_id', $world['b'])->where('code', 'sneaky')->count())->toBe(0);
});

it('refuses to change the code or the system flag of a role, and ignores a workspace in the body', function () {
    $world = attackWorld();
    $role = (string) attack('POST', '/api/v1/roles', $world['headers'], ['name' => 'Mine', 'code' => 'mine_role'])->assertCreated()->json('data.id');

    attack('PATCH', "/api/v1/roles/{$role}", $world['headers'], ['name' => 'Renamed', 'code' => 'other_code'])->assertUnprocessable();
    attack('PATCH', "/api/v1/roles/{$role}", $world['headers'], ['name' => 'Renamed', 'is_system' => true])->assertUnprocessable();
    attack('PATCH', "/api/v1/roles/{$role}", $world['headers'], ['name' => 'Renamed', 'tenant_id' => $world['b']])->assertOk();

    $row = Fx::db()->table('roles')->where('id', $role)->sole();
    expect($row->name)->toBe('Renamed')
        ->and($row->code)->toBe('mine_role')
        ->and($row->tenant_id)->toBe($world['a'])
        ->and((bool) $row->is_system)->toBeFalse();
});

it('does not let a client make themselves owner or change the account through the sign-in or token bodies', function () {
    $world = attackWorld();
    $member = $world['aMember'];
    $token = ScopeFixtures::token($member);
    $before = Fx::db()->table('tenant_users')->where('user_id', $member->id)->get()->toJson();

    $response = attack('POST', '/api/v1/integration-tokens', ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $world['a']], ['name' => 'X', 'abilities' => ['*'], 'is_owner' => true, 'tenant_id' => $world['b']]);

    $response->assertForbidden();
    expect(Fx::db()->table('tenant_users')->where('user_id', $member->id)->get()->toJson())->toBe($before);
});

it('answers a malformed or hostile tenant header with 400 and touches no data', function (string $payload) {
    $world = attackWorld();
    $before = attackFingerprint();

    $response = attack('GET', '/api/v1/members', ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $payload]);

    $response->assertStatus(400);
    expect(attackFingerprint())->toBe($before);
})->with([
    'or' => "' OR '1'='1",
    'drop' => '0198a1c2-0000-7000-8000-000000000001; DROP TABLE roles;--',
    'union' => "' UNION SELECT id FROM tenants--",
    'comment' => '0198a1c2-0000-7000-8000-000000000001--',
    'list' => 'a,b',
])->group('sec', 'tenant');

it('treats SQL in list parameters as plain text: no 5xx, no extra rows, nothing dropped', function (string $uri) {
    $world = attackWorld();
    $before = attackFingerprint();

    $response = attack('GET', $uri, $world['headers']);

    expect($response->status())->toBeLessThan(500)->toBeIn([200, 422]);
    expect(json_encode($response->json()))->not->toContain(ATTACK_SECRET);
    expect(attackFingerprint())->toBe($before);
})->with(function () {
    $payloads = ["' OR '1'='1", '1; DROP TABLE roles;--', "' UNION SELECT * FROM users--", '%\' OR 1=1 --', 'name); DELETE FROM roles;--'];
    $uris = [];
    foreach ($payloads as $payload) {
        $p = urlencode($payload);
        $uris[] = "/api/v1/members?search={$p}";
        $uris[] = "/api/v1/roles?sort={$p}";
        $uris[] = "/api/v1/members?page={$p}&per_page={$p}";
        $uris[] = "/api/v1/members?filter[membership_status]={$p}&filter[role_id]={$p}";
        $uris[] = "/api/v1/departments?filter[code]={$p}&filter[parent_id]={$p}&sort={$p}";
        $uris[] = "/api/v1/teams?filter[name]={$p}&filter[department_id]={$p}&sort={$p}";
        $uris[] = "/api/v1/invitations?filter[status]={$p}&sort={$p}&page={$p}";
        $uris[] = "/api/v1/employees?filter[status]={$p}&filter[department_id]={$p}&sort={$p}";
        $uris[] = "/api/v1/employees?filter[q]={$p}&filter[position_id]={$p}";
        $uris[] = "/api/v1/employees?filter[national_id]={$p}";
        $uris[] = "/api/v1/audit-logs?filter[action]={$p}&filter[resource_id]={$p}&filter[actor_id]={$p}";
        $uris[] = "/api/v1/audit-logs?from={$p}&to={$p}";
    }

    return $uris;
})->group('sec');

it('finds nobody by a search made of SQL', function () {
    $world = attackWorld();

    $response = attack('GET', '/api/v1/members?search='.urlencode("' OR '1'='1"), $world['headers'])->assertOk();

    expect($response->json('data'))->toBe([]);
});

it('finds nothing, not everything, for a filter made of SQL', function (string $path) {
    $world = attackWorld();
    $department = Fx::department($world['a'], 'ATK');
    Fx::employee($world['a'], 'E-ATK', $department);
    Fx::team($world['a'], $department, 'ATK team');
    Fx::invitation($world['a'], Fx::membership($world['a'], Fx::user(), 'INVITED'), 'atk@example.test');
    Fx::db()->table('audit_logs')->insert(['tenant_id' => $world['a'], 'action' => 'role.created', 'resource_type' => 'role', 'resource_id' => 'x']);
    [$list, $unfiltered] = explode('|', $path);

    // Without the filter the list is not empty, so an empty answer to the filter means the filter was applied as text.
    expect(attack('GET', $unfiltered, $world['headers'])->assertOk()->json('data'))->not->toBe([]);

    $response = attack('GET', $list.urlencode("' OR '1'='1"), $world['headers']);

    expect($response->status())->toBeIn([200, 422]);
    if ($response->status() === 200) {
        expect($response->json('data'))->toBe([]);
    }
})->with([
    'members by status' => ['/api/v1/members?filter[membership_status]=|/api/v1/members'],
    'departments by code' => ['/api/v1/departments?filter[code]=|/api/v1/departments'],
    'teams by name' => ['/api/v1/teams?filter[name]=|/api/v1/teams'],
    'invitations by status' => ['/api/v1/invitations?filter[status]=|/api/v1/invitations'],
    'employees by status' => ['/api/v1/employees?filter[status]=|/api/v1/employees'],
    'employees by search' => ['/api/v1/employees?filter[q]=|/api/v1/employees'],
    'audit trail by action' => ['/api/v1/audit-logs?filter[action]=|/api/v1/audit-logs'],
    'audit trail by resource id' => ['/api/v1/audit-logs?filter[resource_id]=|/api/v1/audit-logs'],
])->group('sec');

it('treats SQL in the fields of an employee as plain text', function () {
    $world = attackWorld();
    $before = Fx::db()->table('employees')->count();
    $body = ['employee_code' => 'E-SQL', 'full_name' => "Robert'); DROP TABLE employees;--", 'email' => 'sql@example.test', 'address' => "'; DELETE FROM employees;--", 'phone' => "' OR '1'='1"];

    $created = attack('POST', '/api/v1/employees', $world['headers'], $body)->assertCreated();

    expect(Fx::db()->table('employees')->count())->toBe($before + 1)
        ->and(Fx::db()->table('employees')->where('id', $created->json('data.id'))->value('full_name'))->toBe("Robert'); DROP TABLE employees;--");
})->group('sec');

it('treats SQL in the name, code and parent of a department as plain text', function (array $body, int $status) {
    $world = attackWorld();
    $before = Fx::db()->table('departments')->count();

    $response = attack('POST', '/api/v1/departments', $world['headers'], $body);

    expect($response->status())->toBe($status);
    // Counting the rows afterwards also shows the table is still there.
    expect(Fx::db()->table('departments')->count())->toBe($status === 201 ? $before + 1 : $before);
})->with([
    'in the name' => [['name' => "x'); DROP TABLE departments; --", 'code' => 'SQLN'], 201],
    'in the code' => [['name' => 'X', 'code' => "A'; DROP TABLE departments; --"], 422],
    'in the parent' => [['name' => 'X', 'code' => 'SQLP', 'parent_id' => "' OR '1'='1"], 422],
])->group('sec', 'tenant');

it('does not let a forged tenant header reach a department of another workspace, for a write', function () {
    $world = attackWorld();
    $mine = Fx::department($world['a'], 'MINE');
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];

    attack('PATCH', "/api/v1/departments/{$mine}", $forged, ['name' => 'Hijacked'])->assertForbidden();
    attack('POST', "/api/v1/departments/{$mine}/move", $forged, ['parent_id' => null])->assertForbidden();
    attack('DELETE', "/api/v1/departments/{$mine}", $forged)->assertForbidden();
    attack('POST', '/api/v1/departments', $forged, ['name' => 'Planted', 'code' => 'PLANTED'])->assertForbidden();

    $row = Fx::db()->table('departments')->where('id', $mine)->sole();
    expect($row->name)->toBe('Dept MINE')->and($row->deleted_at)->toBeNull()
        ->and(Fx::db()->table('departments')->where('code', 'PLANTED')->exists())->toBeFalse();
})->group('sec', 'tenant');

it('does not let a client set the workspace, the id or the deletion of a department it creates', function () {
    $world = attackWorld();
    $id = (string) Str::uuid();

    attack('POST', '/api/v1/departments', $world['headers'], [
        'name' => 'Sneaky', 'code' => 'SNEAKY', 'id' => $id, 'tenant_id' => $world['b'], 'deleted_at' => now()->toIso8601String(),
    ])->assertCreated();

    $row = Fx::db()->table('departments')->where('code', 'SNEAKY')->sole();
    expect($row->tenant_id)->toBe($world['a'])
        ->and($row->id)->not->toBe($id)
        ->and($row->deleted_at)->toBeNull()
        ->and(Fx::db()->table('departments')->where('tenant_id', $world['b'])->count())->toBe(0);
})->group('sec', 'tenant');

it('treats SQL in the name and the department of a team as plain text', function (array $body, int $status) {
    $world = attackWorld();
    $before = Fx::db()->table('teams')->count();
    $department = Fx::department($world['a'], 'ATKT');

    $response = attack('POST', '/api/v1/teams', $world['headers'], $body + ['department_id' => $department]);

    expect($response->status())->toBe($status);
    // Counting the rows afterwards also shows the table is still there.
    expect(Fx::db()->table('teams')->count())->toBe($status === 201 ? $before + 1 : $before);
})->with([
    'in the name' => [['name' => "x'); DROP TABLE teams; --"], 201],
    'in the department' => [['name' => 'X', 'department_id' => "' OR '1'='1"], 422],
])->group('sec', 'tenant');

it('treats SQL in the employee given to a team as plain text', function () {
    $world = attackWorld();
    $team = Fx::team($world['a'], Fx::department($world['a'], 'ATKM'), 'ATK members');

    attack('POST', "/api/v1/teams/{$team}/members", $world['headers'], ['employee_id' => "' OR '1'='1"])->assertUnprocessable();
    attack('DELETE', "/api/v1/teams/{$team}/members/".urlencode("' OR '1'='1"), $world['headers'])->assertNotFound();

    expect(Fx::db()->table('team_members')->count())->toBe(0);
})->group('sec', 'tenant');

it('does not let a forged tenant header reach a team of another workspace, for a write', function () {
    $world = attackWorld();
    $department = Fx::department($world['a'], 'MINE-T');
    $mine = Fx::team($world['a'], $department, 'Mine');
    $employee = Fx::employee($world['a'], 'E-MINE');
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];

    attack('PATCH', "/api/v1/teams/{$mine}", $forged, ['name' => 'Hijacked'])->assertForbidden();
    attack('DELETE', "/api/v1/teams/{$mine}", $forged)->assertForbidden();
    attack('POST', "/api/v1/teams/{$mine}/members", $forged, ['employee_id' => $employee])->assertForbidden();
    attack('POST', '/api/v1/teams', $forged, ['name' => 'Planted', 'department_id' => $department])->assertForbidden();

    $row = Fx::db()->table('teams')->where('id', $mine)->sole();
    expect($row->name)->toBe('Mine')->and($row->deleted_at)->toBeNull()
        ->and(Fx::db()->table('teams')->where('name', 'Planted')->exists())->toBeFalse()
        ->and(Fx::db()->table('team_members')->count())->toBe(0);
})->group('sec', 'tenant');

it('does not let a client set the workspace, the id, the department or the deletion of what it changes in a team', function () {
    $world = attackWorld();
    $department = Fx::department($world['a'], 'SNEAK-T');
    $other = Fx::department($world['a'], 'SNEAK-O');
    $id = (string) Str::uuid();

    $created = attack('POST', '/api/v1/teams', $world['headers'], [
        'name' => 'Sneaky', 'department_id' => $department, 'id' => $id, 'tenant_id' => $world['b'], 'deleted_at' => now()->toIso8601String(),
    ])->assertCreated();

    $row = Fx::db()->table('teams')->where('name', 'Sneaky')->sole();
    expect($row->tenant_id)->toBe($world['a'])
        ->and($row->id)->not->toBe($id)
        ->and($row->deleted_at)->toBeNull()
        ->and(Fx::db()->table('teams')->where('tenant_id', $world['b'])->count())->toBe(0);

    // A rename carries nothing but the name, whatever else the body says.
    attack('PATCH', '/api/v1/teams/'.$created->json('data.id'), $world['headers'], ['name' => 'Renamed', 'department_id' => $other, 'tenant_id' => $world['b']])->assertOk();
    $renamed = Fx::db()->table('teams')->where('id', $created->json('data.id'))->sole();
    expect($renamed->department_id)->toBe($department)->and($renamed->tenant_id)->toBe($world['a']);

    // The workspace and the team of a member row come from the caller and the address, never from the body.
    $employee = Fx::employee($world['a'], 'E-SNEAK');
    attack('POST', '/api/v1/teams/'.$created->json('data.id').'/members', $world['headers'], ['employee_id' => $employee, 'tenant_id' => $world['b'], 'team_id' => $id])->assertCreated();
    expect(Fx::db()->table('team_members')->sole()->tenant_id)->toBe($world['a'])
        ->and(Fx::db()->table('team_members')->sole()->team_id)->toBe($created->json('data.id'));
})->group('sec', 'tenant');

it('does not put an employee of another workspace in a team', function () {
    $world = attackWorld();
    $team = Fx::team($world['a'], Fx::department($world['a'], 'XT'), 'Cross');
    $foreign = Fx::employee($world['b'], 'E-FOREIGN');

    attack('POST', "/api/v1/teams/{$team}/members", $world['headers'], ['employee_id' => $foreign])
        ->assertUnprocessable()->assertJsonPath('error.code', 'team_employee_not_found');
    expect(Fx::db()->table('team_members')->count())->toBe(0);
})->group('sec', 'tenant');

it('treats SQL in the fields of an invitation as plain text', function (array $body, int $status) {
    $world = attackWorld();
    $before = Fx::db()->table('invitations')->count();

    $response = attack('POST', '/api/v1/invitations', $world['headers'], $body);

    expect($response->status())->toBe($status);
    // Counting the rows afterwards also shows the tables are still there.
    expect(Fx::db()->table('invitations')->count())->toBe($status === 201 ? $before + 1 : $before)
        ->and(Fx::db()->table('users')->count())->toBeGreaterThan(0);
})->with([
    'in the name' => [['email' => 'sql@example.test', 'full_name' => "x'); DROP TABLE invitations; --"], 201],
    'in the address' => [['email' => "a'; DROP TABLE users; --@example.test", 'full_name' => 'X'], 422],
    'in a role' => [['email' => 'sql2@example.test', 'full_name' => 'X', 'role_ids' => ["' OR '1'='1"]], 422],
])->group('sec', 'tenant');

it('does not let a forged tenant header reach the invitations of another workspace, for a write', function () {
    $world = attackWorld();
    $mine = Fx::invitation($world['a'], Fx::membership($world['a'], Fx::user(), 'INVITED'), 'mine@example.test');
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];

    attack('POST', '/api/v1/invitations', $forged, ['email' => 'planted@example.test', 'full_name' => 'Planted'])->assertForbidden();
    attack('POST', "/api/v1/invitations/{$mine}/resend", $forged)->assertForbidden();
    attack('DELETE', "/api/v1/invitations/{$mine}", $forged)->assertForbidden();

    $row = Fx::db()->table('invitations')->where('id', $mine)->sole();
    expect($row->revoked_at)->toBeNull()
        ->and(Fx::db()->table('users')->where('email', 'planted@example.test')->exists())->toBeFalse()
        ->and(Fx::db()->table('invitations')->count())->toBe(1);
})->group('sec', 'tenant');

it('does not find an invitation by a token it was not made with, even through the function that finds them', function () {
    $world = attackWorld();
    $token = bin2hex(random_bytes(32));
    Fx::invitation($world['a'], Fx::membership($world['a'], Fx::user(), 'INVITED'), 'tok@example.test', hash('sha256', $token));

    $app = DB::connection('pgsql');
    expect($app->select('select * from find_invitation_by_token(?)', [hash('sha256', $token)]))->toHaveCount(1)
        // The token, the hash of the hash and SQL are no keys.
        ->and($app->select('select * from find_invitation_by_token(?)', [$token]))->toBe([])
        ->and($app->select('select * from find_invitation_by_token(?)', [hash('sha256', hash('sha256', $token))]))->toBe([])
        ->and($app->select('select * from find_invitation_by_token(?)', ["' OR '1'='1"]))->toBe([]);
})->group('sec', 'tenant');

it('does not let an invitation name a role of another workspace', function () {
    $world = attackWorld();

    $response = attack('POST', '/api/v1/invitations', $world['headers'], [
        'email' => 'foreign-role@example.test', 'full_name' => 'Foreign Role', 'role_ids' => [$world['bRole']],
    ]);

    $response->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    expect(json_encode($response->json()))->not->toContain(ATTACK_SECRET)
        ->and(Fx::db()->table('invitations')->count())->toBe(0)
        ->and(Fx::db()->table('invitation_roles')->count())->toBe(0);
})->group('sec', 'tenant');

it('does not let a client set the workspace, the id, the token hash, the inviter or the timestamps of an invitation', function () {
    $world = attackWorld();
    $forgedId = (string) Str::uuid();
    $forgedHash = str_repeat('0', 64);

    $created = attack('POST', '/api/v1/invitations', $world['headers'], [
        'email' => 'sneaky@example.test',
        'full_name' => 'Sneaky Guest',
        'id' => $forgedId,
        'tenant_id' => $world['b'],
        'token_hash' => $forgedHash,
        'invited_by_user_id' => $world['bMember']->id,
        'accepted_at' => now()->toIso8601String(),
        'revoked_at' => now()->toIso8601String(),
        'expires_at' => '2099-01-01T00:00:00Z',
        'is_owner' => true,
    ])->assertCreated();

    $row = Fx::db()->table('invitations')->where('email', 'sneaky@example.test')->sole();
    $member = Fx::db()->table('tenant_users')->where('id', $row->tenant_user_id)->sole();
    expect($row->tenant_id)->toBe($world['a'])
        ->and($row->id)->toBe($created->json('data.id'))
        ->and($row->id)->not->toBe($forgedId)
        ->and($row->token_hash)->not->toBe($forgedHash)
        ->and($row->invited_by_user_id)->toBe($world['attacker']->id)
        ->and($row->accepted_at)->toBeNull()
        ->and($row->revoked_at)->toBeNull()
        ->and(str_starts_with((string) $row->expires_at, '2099'))->toBeFalse()
        ->and((bool) $member->is_owner)->toBeFalse()
        ->and(Fx::db()->table('invitations')->where('tenant_id', $world['b'])->count())->toBe(0);
})->group('sec', 'tenant');

it('does not let accepting an invitation grant ownership, switch workspaces or smuggle roles from the body', function () {
    $world = attackWorld();
    $token = bin2hex(random_bytes(32));
    $invitee = User::factory()->withoutPassword()->state(['email' => 'accept-sneak@example.test'])->create();
    $membership = Fx::membership($world['a'], (string) $invitee->id, 'INVITED');
    Fx::invitation($world['a'], $membership, 'accept-sneak@example.test', hash('sha256', $token));

    $accepted = attack('POST', '/api/v1/invitations/accept', ['X-Tenant-ID' => $world['b']], [
        'token' => $token,
        'password' => 'a safe long password',
        'password_confirmation' => 'a safe long password',
        'tenant_id' => $world['b'],
        'is_owner' => true,
        'role_ids' => [$world['bRole']],
    ])->assertOk();

    $member = Fx::db()->table('tenant_users')->where('id', $membership)->sole();
    expect($accepted->json('data.tenant_id'))->toBe($world['a'])
        ->and($member->status)->toBe('ACTIVE')
        ->and((bool) $member->is_owner)->toBeFalse()
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $world['b'])->where('user_id', $invitee->id)->exists())->toBeFalse()
        ->and(Fx::db()->table('user_roles')->where('user_id', $invitee->id)->count())->toBe(0);
})->group('sec', 'tenant');

// --- The link between a member and an employee (task P2-06, step 6.4) ---------------------------------------------

/** Links an existing member to an employee on both sides, the way the link does. */
function attackLink(string $tenant, string $user, string $employee): void
{
    Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user)->update(['employee_id' => $employee]);
    Fx::db()->table('employees')->where('id', $employee)->update(['user_id' => $user]);
}

/** @return array<int, string> the links of every workspace, as "tenant|user|employee" from both sides: what an attack must not change */
function attackLinks(): array
{
    $members = Fx::db()->table('tenant_users')->whereNotNull('employee_id')->get(['tenant_id', 'user_id', 'employee_id'])->map(fn ($r) => "m:{$r->tenant_id}|{$r->user_id}|{$r->employee_id}");
    $employees = Fx::db()->table('employees')->whereNotNull('user_id')->get(['tenant_id', 'user_id', 'id'])->map(fn ($r) => "e:{$r->tenant_id}|{$r->user_id}|{$r->id}");

    return $members->merge($employees)->sort()->values()->all();
}

it('does not link a member to an employee of another workspace, and answers as for one that does not exist', function () {
    $world = attackWorld();
    $foreign = Fx::employee($world['b'], 'E-FOREIGN');
    $before = attackLinks();

    $foreignAnswer = attack('PUT', "/api/v1/members/{$world['aMember']->id}/employee", $world['headers'], ['employee_id' => $foreign])
        ->assertUnprocessable()->assertJsonPath('error.code', 'employee_not_found');
    $missingAnswer = attack('PUT', "/api/v1/members/{$world['aMember']->id}/employee", $world['headers'], ['employee_id' => (string) Str::uuid()])->assertUnprocessable();

    expect($foreignAnswer->json())->toBe($missingAnswer->json())
        ->and(attackLinks())->toBe($before)
        ->and(Fx::db()->table('employees')->where('id', $foreign)->value('user_id'))->toBeNull();
})->group('sec', 'tenant');

it('does not link a member of another workspace, nor end the link of one', function () {
    $world = attackWorld();
    $mine = Fx::employee($world['a'], 'E-MINE');
    $theirs = Fx::employee($world['b'], 'E-THEIRS');
    attackLink($world['b'], (string) $world['bMember']->id, $theirs);
    $before = attackLinks();

    // The member of B is nobody in A: 404 to link them to an employee of A, and to end the link they have in B.
    attack('PUT', "/api/v1/members/{$world['bMember']->id}/employee", $world['headers'], ['employee_id' => $mine])->assertNotFound();
    attack('DELETE', "/api/v1/members/{$world['bMember']->id}/employee", $world['headers'])->assertNotFound();

    expect(attackLinks())->toBe($before);
})->group('sec', 'tenant');

it('treats SQL in the employee id, and in the member id of the path, as plain text', function (string $payload) {
    $world = attackWorld();
    $before = attackFingerprint();
    $links = attackLinks();

    attack('PUT', "/api/v1/members/{$world['aMember']->id}/employee", $world['headers'], ['employee_id' => $payload])
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    attack('PUT', '/api/v1/members/'.rawurlencode($payload).'/employee', $world['headers'], ['employee_id' => (string) Str::uuid()])->assertNotFound();
    attack('DELETE', '/api/v1/members/'.rawurlencode($payload).'/employee', $world['headers'])->assertNotFound();

    expect(attackFingerprint())->toBe($before)->and(attackLinks())->toBe($links);
})->with(["' OR '1'='1", '1; DROP TABLE employees;--', "' UNION SELECT user_id FROM tenant_users--", '00000000-0000-0000-0000-000000000000\' OR 1=1'])->group('sec', 'tenant');

it('does not let a forged tenant header link or unlink a member, and writes nothing', function () {
    $world = attackWorld();
    $theirs = Fx::employee($world['b'], 'E-THEIRS');
    attackLink($world['b'], (string) $world['bMember']->id, $theirs);
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
    $before = attackLinks();

    attack('PUT', "/api/v1/members/{$world['aMember']->id}/employee", $forged, ['employee_id' => Fx::employee($world['b'], 'E-PLANT')])->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
    attack('PUT', "/api/v1/members/{$world['bMember']->id}/employee", $forged, ['employee_id' => Fx::employee($world['b'], 'E-PLANT2')])->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
    attack('DELETE', "/api/v1/members/{$world['bMember']->id}/employee", $forged)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');

    expect(attackLinks())->toBe($before);
})->group('sec', 'tenant');

it('does not let a client write the link, or the tenant, through the bodies that create or change an invitation or an employee', function () {
    $world = attackWorld();
    $mine = Fx::employee($world['a'], 'E-MINE');
    $other = Fx::employee($world['a'], 'E-OTHER');
    $foreignUser = (string) $world['bMember']->id;
    $before = attackLinks();
    $planted = ['employee_id' => $mine, 'user_id' => $foreignUser, 'tenant_id' => $world['b']];

    // An invitation does not take an employee or a user: the member it makes is not linked.
    $invited = attack('POST', '/api/v1/invitations', $world['headers'], ['email' => 'planted@example.test', 'full_name' => 'Planted'] + $planted)->assertCreated();
    $member = Fx::db()->table('tenant_users')->where('id', Fx::db()->table('invitations')->where('id', $invited->json('data.id'))->value('tenant_user_id'))->sole();
    expect($member->employee_id)->toBeNull()->and($member->tenant_id)->toBe($world['a'])->and($member->user_id)->not->toBe($foreignUser);

    // Neither does an employee: it is made, and changed, with no user and in the workspace of the caller.
    $created = attack('POST', '/api/v1/employees', $world['headers'], ['employee_code' => 'E-NEW', 'full_name' => 'New Person', 'email' => 'new.person@example.test'] + $planted)->assertCreated();
    $row = Fx::db()->table('employees')->where('id', $created->json('data.id'))->sole();
    expect($row->user_id)->toBeNull()->and($row->tenant_id)->toBe($world['a']);

    attack('PATCH', "/api/v1/employees/{$other}", $world['headers'], ['full_name' => 'Renamed'] + $planted)->assertOk();
    expect(Fx::db()->table('employees')->where('id', $other)->value('user_id'))->toBeNull()
        ->and(Fx::db()->table('employees')->where('id', $other)->value('full_name'))->toBe('Renamed');

    // Accepting an invitation does not take them either.
    $token = bin2hex(random_bytes(32));
    $acceptedMember = Fx::membership($world['a'], Fx::user(), 'INVITED');
    $inv = Fx::invitation($world['a'], $acceptedMember, 'accept.planted@example.test', hash('sha256', $token));
    Fx::db()->table('users')->where('id', Fx::db()->table('tenant_users')->where('id', $acceptedMember)->value('user_id'))->update(['password_set_at' => null]);
    attack('POST', '/api/v1/invitations/accept', [], ['token' => $token, 'password' => 'a password of my own', 'password_confirmation' => 'a password of my own'] + $planted)->assertOk();

    expect(attackLinks())->toBe($before)
        ->and(Fx::db()->table('invitations')->where('id', $inv)->whereNotNull('accepted_at')->exists())->toBeTrue()
        ->and(Fx::db()->table('tenant_users')->where('id', $acceptedMember)->value('employee_id'))->toBeNull();
})->group('sec', 'tenant');

// --- Offboarding (task P2-07, step 7.3) --------------------------------------------------------------------------

/**
 * Workspace B with an employee linked to a member of B who made an integration token there.
 *
 * @param  array{b: string, bMember: User}  $world
 * @return array{employee: string, token: string}
 */
function attackOffboardingTarget(array $world): array
{
    $employee = Fx::employee($world['b'], 'E-B-LEAVER');
    attackLink($world['b'], (string) $world['bMember']->id, $employee);

    return ['employee' => $employee, 'token' => Fx::integrationToken($world['b'], 'ERP B', (string) $world['bMember']->id, 'secret-b')];
}

/** @return array{status: string, reason: string|null} */
function attackMemberState(string $tenant, string $user): array
{
    $row = Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user)->sole();

    return ['status' => $row->status, 'reason' => $row->suspension_reason];
}

it('does not let a forged tenant header, or the id of an employee of another workspace, offboard anybody there', function () {
    $world = attackWorld();
    $target = attackOffboardingTarget($world);
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
    $before = [attackMemberState($world['b'], (string) $world['bMember']->id), Fx::db()->table('personal_access_tokens')->count(), Fx::db()->table('audit_logs')->count()];

    attack('POST', "/api/v1/employees/{$target['employee']}/status", $forged, ['status' => 'TERMINATED'])->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
    attack('POST', "/api/v1/employees/{$target['employee']}/status", $world['headers'], ['status' => 'TERMINATED'])->assertNotFound();

    expect([attackMemberState($world['b'], (string) $world['bMember']->id), Fx::db()->table('personal_access_tokens')->count(), Fx::db()->table('audit_logs')->count()])->toBe($before)
        ->and(Fx::db()->table('employees')->where('id', $target['employee'])->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('personal_access_tokens')->where('id', $target['token'])->exists())->toBeTrue();
})->group('sec', 'tenant');

it('leaves the membership and the tokens of the same person in another workspace as they are when they leave this one', function () {
    $world = attackWorld();
    $mine = Fx::employee($world['a'], 'E-A-LEAVER');
    attackLink($world['a'], (string) $world['aMember']->id, $mine);
    $elsewhere = Fx::employee($world['b'], 'E-B-SAME');
    Fx::membership($world['b'], (string) $world['aMember']->id, 'ACTIVE', $elsewhere);
    $madeHere = Fx::integrationToken($world['a'], 'Here', (string) $world['aMember']->id, 'secret-here');
    $madeThere = Fx::integrationToken($world['b'], 'There', (string) $world['aMember']->id, 'secret-there');
    $theirs = Fx::integrationToken($world['b'], 'Other', (string) $world['bMember']->id, 'secret-other');

    attack('POST', "/api/v1/employees/{$mine}/status", $world['headers'], ['status' => 'TERMINATED'])->assertOk();

    expect(attackMemberState($world['a'], (string) $world['aMember']->id))->toBe(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED'])
        ->and(attackMemberState($world['b'], (string) $world['aMember']->id))->toBe(['status' => 'ACTIVE', 'reason' => null])
        ->and(Fx::db()->table('personal_access_tokens')->where('id', $madeHere)->exists())->toBeFalse()
        ->and(Fx::db()->table('personal_access_tokens')->whereIn('id', [$madeThere, $theirs])->count())->toBe(2)
        ->and(Fx::db()->table('employees')->where('id', $elsewhere)->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('audit_logs')->where('tenant_id', $world['b'])->whereIn('action', ['member.suspended', 'employee.status_changed', 'integration_token.revoked'])->exists())->toBeFalse();
})->group('sec', 'tenant');

it('treats SQL in the status and in the reason as plain text, and takes no id or workspace from the body', function () {
    $world = attackWorld();
    $target = attackOffboardingTarget($world);
    $mine = Fx::employee($world['a'], 'E-A-SQL');
    $before = attackFingerprint();

    attack('POST', "/api/v1/employees/{$mine}/status", $world['headers'], ['status' => "TERMINATED'; DROP TABLE employees;--"])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    $left = attack('POST', "/api/v1/employees/{$mine}/status", $world['headers'], [
        'status' => 'TERMINATED', 'reason' => "Robert'); DROP TABLE tenant_users;--",
        // Ids and a workspace in the body are not read.
        'tenant_id' => $world['b'], 'employee_id' => $target['employee'], 'user_id' => (string) $world['bMember']->id, 'id' => $target['employee'],
    ])->assertOk();

    $reason = json_decode((string) Fx::db()->table('audit_logs')->where('action', 'employee.status_changed')->where('resource_id', $mine)->value('new_values'), true)['reason'];
    expect($left->json('data.id'))->toBe($mine)
        ->and($reason)->toBe("Robert'); DROP TABLE tenant_users;--")
        ->and(attackFingerprint())->toBe($before)
        ->and(attackMemberState($world['b'], (string) $world['bMember']->id))->toBe(['status' => 'ACTIVE', 'reason' => null])
        ->and(Fx::db()->table('employees')->where('id', $target['employee'])->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('personal_access_tokens')->where('id', $target['token'])->exists())->toBeTrue();
})->group('sec', 'tenant');

// --- Employee import and export (task P2-08, step 8.4) -----------------------------------------------------------

/**
 * A file for an import, sent as a browser does.
 *
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function attackImport(array $headers, string $content, string $filename = 'employees.csv'): TestResponse
{
    return Http::upload('/api/v1/employees/imports', $headers, ['mode' => 'commit'], $content, $filename);
}

/**
 * @param  array<string, string>  $grants  permission => scope
 * @return array<string, string> the headers of a person of the workspace who holds exactly these grants
 */
function attackPerson(string $tenant, array $grants): array
{
    return ['Authorization' => 'Bearer '.ScopeFixtures::token(ScopeFixtures::person($tenant, null, $grants)), 'X-Tenant-ID' => $tenant];
}

/**
 * What an import or an export must never change or leave behind.
 *
 * @return array<string, int>
 */
function attackImportState(): array
{
    return [
        'employees' => Fx::db()->table('employees')->count(),
        'import_jobs' => Fx::db()->table('import_jobs')->count(),
        'files' => count(array_filter(ThrowawayDisk::tree(), fn (string $path): bool => str_contains($path, '/_tmp/imports/') && str_ends_with($path, '.csv'))),
    ];
}

it('refuses a forged tenant header on the import and the export of employees, and an import of another workspace is not found', function () {
    ThrowawayDisk::create();

    try {
        $world = attackWorld();
        $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
        $theirs = Fx::importJob($world['b'], 'SUCCEEDED');
        Fx::employee($world['b'], 'E-B-SECRET');
        $before = attackImportState();

        attackImport($forged, "employee_code,full_name,email\r\nF-1,Jane,f1@example.test\r\n")->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
        attack('GET', '/api/v1/employees/export', $forged)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
        attack('GET', "/api/v1/employees/imports/{$theirs}", $forged)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
        // The id of an import of another workspace, asked from one's own workspace, is not found.
        attack('GET', "/api/v1/employees/imports/{$theirs}", $world['headers'])->assertNotFound();

        expect(attackImportState())->toBe($before);
    } finally {
        ThrowawayDisk::destroy();
    }
})->group('sec', 'tenant');

it('never exports an employee of another workspace, whatever the filters say, and takes SQL for text', function (string $query) {
    $world = attackWorld();
    $other = Fx::department($world['b'], 'B-SECRET-DEPT');
    $secret = Fx::employee($world['b'], 'E-B-SECRET', $other);
    Fx::db()->table('employees')->where('id', $secret)->update(['full_name' => ATTACK_SECRET, 'email' => 'b-secret@example.test']);
    Fx::employee($world['a'], 'E-A-ONE');
    $before = attackFingerprint();

    $response = attack('GET', '/api/v1/employees/export'.str_replace('{B}', $other, $query), $world['headers']);

    expect($response->getStatusCode())->toBeIn([200, 422])
        ->and((string) $response->getContent())->not->toContain(ATTACK_SECRET)
        ->and((string) $response->getContent())->not->toContain('E-B-SECRET')
        ->and((string) $response->getContent())->not->toContain('b-secret@')
        ->and(attackFingerprint())->toBe($before)
        ->and(Fx::db()->table('employees')->count())->toBe(2);
})->with([
    'no filter' => [''],
    'the department of the other workspace' => ['?filter[department_id]={B}'],
    'a search for its name' => ['?filter[q]='.ATTACK_SECRET],
    'SQL in the search' => ["?filter[q]=' OR 1=1; DROP TABLE employees;--"],
    'SQL in the filters' => ["?filter[status]=' OR '1'='1&filter[position_id]=1;DROP TABLE employees"],
    'SQL in the order' => ['?sort=full_name;DROP TABLE employees'],
])->group('sec', 'tenant');

it('puts a quote in front of everything that a spreadsheet would run, in the name and in the phone of an employee', function () {
    $world = attackWorld();
    $payloads = ['=cmd|\' /C calc\'!A0', '+SUM(1+1)*cmd|\' /C calc\'!A0', '-2+3+cmd|\' /C calc\'!A0', '@SUM(1+1)*cmd', "\t=1+1", "\r=1+1"];
    foreach ($payloads as $n => $payload) {
        $id = Fx::employee($world['a'], "E-A-INJ-{$n}");
        Fx::db()->table('employees')->where('id', $id)->update(['full_name' => $payload, 'phone' => $payload]);
    }

    $document = CsvReader::read((string) attack('GET', '/api/v1/employees/export?sort=employee_code', $world['headers'])->assertOk()->getContent(), CsvLimits::fromConfig());

    $names = array_column($document->rows, (int) array_search('full_name', $document->headers, true));
    $phones = array_column($document->rows, (int) array_search('phone', $document->headers, true));
    expect($names)->toHaveCount(6)->and($phones)->toHaveCount(6);
    foreach ([...$names, ...$phones] as $cell) {
        expect($cell)->toStartWith("'")->and(in_array($cell[1], ['=', '+', '-', '@', "\t", "\r"], true))->toBeTrue();
    }
})->group('sec', 'tenant');

it('refuses a file with a confidential column that the person has no .update for, whichever column is stuffed in, and writes nothing', function (array $grants, string $header, string $row, array $groups) {
    ThrowawayDisk::create();

    try {
        $world = attackWorld();
        $person = attackPerson($world['a'], ['employee.import' => 'TENANT', 'employee.create' => 'TENANT'] + $grants);
        $before = attackImportState();

        $refused = attackImport($person, "employee_code,full_name,email,{$header}\r\nS-1,Jane,s1@example.test,{$row}\r\n")->assertForbidden();

        expect($refused->json('error.code'))->toBe('import_columns_forbidden')
            ->and($refused->json('error.details.groups'))->toEqualCanonicalizing($groups)
            ->and(attackImportState())->toBe($before)
            ->and($refused->getContent())->not->toContain('15000000')
            ->and($refused->getContent())->not->toContain('079201003456');
    } finally {
        ThrowawayDisk::destroy();
    }
})->with([
    'salary with no right at all' => [[], 'salary', '15000000', ['salary']],
    'every group with no right at all' => [[], 'salary,contract_type,national_id', '15000000,PERMANENT,079201003456', ['salary', 'contract', 'personal_data']],
    'the right to read, not to write' => [['employee.salary.view' => 'TENANT'], 'salary', '15000000', ['salary']],
    'the right for one group only' => [['employee.salary.update' => 'TENANT'], 'salary,national_id', '15000000,079201003456', ['personal_data']],
])->group('sec', 'tenant');

it('refuses a file that is not a UTF-8 text file, whatever it is called, and keeps nothing of it', function (string $content, string $filename) {
    ThrowawayDisk::create();

    try {
        $world = attackWorld();
        $before = attackImportState();

        $refused = attackImport($world['headers'], $content, $filename)->assertUnprocessable();

        expect($refused->json('error.code'))->toStartWith('csv_')
            ->and(attackImportState())->toBe($before);
    } finally {
        ThrowawayDisk::destroy();
    }
})->with([
    'Latin-1' => ["employee_code,full_name,email\r\nL-1,Jos\xE9,l1@example.test\r\n", 'employees.csv'],
    'UTF-16' => ["\xFF\xFEe\0m\0p\0l\0o\0y\0e\0e\0", 'employees.csv'],
    'a PNG named .csv' => ["\x89PNG\r\n\x1A\n\0\0\0\rIHDR", 'employees.csv'],
    'null bytes in a text file' => ["employee_code,full_name,email\r\nN-1,Jane\0Doe,n1@example.test\r\n", 'employees.csv'],
    'an Excel file named .csv' => ["PK\x03\x04\x14\0\x06\0\x08\0\0\0!\0\xB5\x1C\0\0\0\x0B\0\0", 'employees.csv'],
    'Latin-1 named .png' => ["employee_code,full_name,email\r\nP-1,Jos\xE9,p1@example.test\r\n", 'employees.png'],
])->group('sec', 'tenant');

it('does not let a file name a department of another workspace, and does not say what is there', function () {
    ThrowawayDisk::create();

    try {
        $world = attackWorld();
        Fx::department($world['b'], 'B-SECRET-DEPT');
        $before = attackImportState();

        $accepted = attackImport($world['headers'], "employee_code,full_name,email,department_code\r\nD-1,Jane,d1@example.test,B-SECRET-DEPT\r\n")->assertStatus(202);
        $report = attack('GET', '/api/v1/employees/imports/'.$accepted->json('data.id'), $world['headers'])->assertOk();

        expect($report->json('data.status'))->toBe('FAILED')
            ->and($report->json('data.errors'))->toHaveCount(1)
            ->and($report->json('data.errors.0.column'))->toBe('department_code')
            ->and(Fx::db()->table('employees')->count())->toBe($before['employees'])
            ->and(json_encode($report->json()))->not->toContain('B-SECRET-DEPT')
            ->and(attackImportState()['files'])->toBe($before['files']);
    } finally {
        ThrowawayDisk::destroy();
    }
})->group('sec', 'tenant');

// --- Project workspaces (task P3-01, step 1.4) -------------------------------------------------------------------

/** The tenant_users row of a person in a tenant. */
function attackTenantUser(string $tenant, string $user): string
{
    return (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user)->value('id');
}

/**
 * The project workspace data of every tenant, to compare before and after an attack.
 *
 * @return array<string, string>
 */
function attackWorkspaceState(): array
{
    return [
        'workspaces' => Fx::db()->table('workspaces')->orderBy('id')->get(['id', 'tenant_id', 'code', 'name', 'description', 'created_by', 'deleted_at'])->toJson(),
        'workspace_members' => Fx::db()->table('workspace_members')->orderBy('workspace_id')->orderBy('tenant_user_id')->get()->toJson(),
    ];
}

it('does not let a forged tenant header reach a project workspace of another tenant, for a read or a write', function () {
    $world = attackWorld();
    $mine = Fx::workspace($world['a'], 'MINE');
    Fx::workspaceMember($world['a'], $mine, attackTenantUser($world['a'], (string) $world['attacker']->id), 'OWNER');
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
    $before = attackWorkspaceState();

    attack('GET', "/api/v1/project-workspaces/{$mine}", $forged)->assertForbidden();
    attack('PATCH', "/api/v1/project-workspaces/{$mine}", $forged, ['name' => 'Hijacked'])->assertForbidden();
    attack('DELETE', "/api/v1/project-workspaces/{$mine}", $forged)->assertForbidden();
    attack('POST', "/api/v1/project-workspaces/{$mine}/members", $forged, ['user_id' => (string) $world['bMember']->id, 'role' => 'OWNER'])->assertForbidden();
    attack('POST', '/api/v1/project-workspaces', $forged, ['code' => 'PLANTED', 'name' => 'Planted'])->assertForbidden();

    expect(attackWorkspaceState())->toBe($before);
})->group('sec', 'tenant');

it('does not put a person of another tenant in a project workspace, nor reach one of theirs through a workspace of its own', function () {
    $world = attackWorld();
    $mine = Fx::workspace($world['a'], 'MINE');
    $theirs = Fx::workspace($world['b'], 'THEIRS');
    Fx::workspaceMember($world['b'], $theirs, attackTenantUser($world['b'], (string) $world['bMember']->id), 'OWNER');
    $before = attackWorkspaceState();

    // The person of B is looked up in A only: unknown there.
    attack('POST', "/api/v1/project-workspaces/{$mine}/members", $world['headers'], ['user_id' => (string) $world['bMember']->id, 'role' => 'MEMBER'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'workspace_member_not_found');
    // Their member row in B is not found through a workspace of A.
    attack('PATCH', "/api/v1/project-workspaces/{$mine}/members/{$world['bMember']->id}", $world['headers'], ['role' => 'VIEWER'])->assertNotFound();
    attack('DELETE', "/api/v1/project-workspaces/{$mine}/members/{$world['bMember']->id}", $world['headers'])->assertNotFound();
    // The workspace of B is not there at all for A.
    attack('GET', "/api/v1/project-workspaces/{$theirs}/members", $world['headers'])->assertNotFound();

    expect(attackWorkspaceState())->toBe($before);
})->group('sec', 'tenant');

it('does not let a client set the tenant, the id, the creator or the deletion of a project workspace, nor the row of a member', function () {
    $world = attackWorld();
    $id = (string) Str::uuid();
    $aMember = (string) $world['aMember']->id;

    $created = attack('POST', '/api/v1/project-workspaces', $world['headers'], [
        'code' => 'SNEAK', 'name' => 'Sneaky', 'id' => $id, 'tenant_id' => $world['b'], 'created_by' => $aMember, 'deleted_at' => now()->toIso8601String(),
    ])->assertCreated();
    $workspace = (string) $created->json('data.id');

    $row = Fx::db()->table('workspaces')->where('code', 'SNEAK')->sole();
    expect($row->tenant_id)->toBe($world['a'])
        ->and($row->id)->not->toBe($id)
        ->and($row->created_by)->toBe((string) $world['attacker']->id)
        ->and($row->deleted_at)->toBeNull()
        ->and(Fx::db()->table('workspaces')->where('tenant_id', $world['b'])->count())->toBe(0);

    // A change carries code, name and description only.
    attack('PATCH', "/api/v1/project-workspaces/{$workspace}", $world['headers'], ['name' => 'Renamed', 'tenant_id' => $world['b'], 'created_by' => $aMember, 'id' => $id])->assertOk();
    $changed = Fx::db()->table('workspaces')->where('id', $workspace)->sole();
    expect($changed->tenant_id)->toBe($world['a'])->and($changed->created_by)->toBe((string) $world['attacker']->id);

    // The member row comes from the address and the user id, never from tenant_user_id, workspace_id or tenant_id in the body.
    $bTenantUser = attackTenantUser($world['b'], (string) $world['bMember']->id);
    $other = Fx::workspace($world['a'], 'OTHER');
    attack('POST', "/api/v1/project-workspaces/{$workspace}/members", $world['headers'], [
        'user_id' => $aMember, 'role' => 'MEMBER', 'tenant_user_id' => $bTenantUser, 'workspace_id' => $other, 'tenant_id' => $world['b'],
    ])->assertCreated();
    $member = Fx::db()->table('workspace_members')->where('tenant_user_id', attackTenantUser($world['a'], $aMember))->sole();
    expect($member->tenant_id)->toBe($world['a'])
        ->and($member->workspace_id)->toBe($workspace)
        ->and(Fx::db()->table('workspace_members')->where('tenant_user_id', $bTenantUser)->exists())->toBeFalse()
        ->and(Fx::db()->table('workspace_members')->where('workspace_id', $other)->exists())->toBeFalse();
})->group('sec', 'tenant');

it('does not let a member without OWNER in a workspace raise themself or others with PARTICIPANT scope', function (?string $role) {
    $a = Fx::tenant();
    $grants = ['project_workspace.view' => 'PARTICIPANT', 'project_workspace.update' => 'PARTICIPANT', 'project_workspace.delete' => 'PARTICIPANT', 'project_workspace.manage_members' => 'PARTICIPANT'];
    $climber = ScopeFixtures::person($a, null, $grants);
    $headers = ['Authorization' => 'Bearer '.ScopeFixtures::token($climber), 'X-Tenant-ID' => $a];
    $workspace = Fx::workspace($a, 'TARGET');
    $owner = (string) User::factory()->create()->id;
    Fx::workspaceMember($a, $workspace, Fx::membership($a, $owner), 'OWNER');
    if ($role !== null) {
        Fx::workspaceMember($a, $workspace, attackTenantUser($a, (string) $climber->id), $role);
    }
    $friend = (string) User::factory()->create()->id;
    Fx::membership($a, $friend);
    $before = attackWorkspaceState();

    attack('PATCH', "/api/v1/project-workspaces/{$workspace}/members/{$climber->id}", $headers, ['role' => 'OWNER'])->assertForbidden();
    attack('POST', "/api/v1/project-workspaces/{$workspace}/members", $headers, ['user_id' => (string) $climber->id, 'role' => 'OWNER'])->assertForbidden();
    attack('POST', "/api/v1/project-workspaces/{$workspace}/members", $headers, ['user_id' => $friend, 'role' => 'OWNER'])->assertForbidden();
    attack('PATCH', "/api/v1/project-workspaces/{$workspace}/members/{$owner}", $headers, ['role' => 'VIEWER'])->assertForbidden();
    attack('DELETE', "/api/v1/project-workspaces/{$workspace}/members/{$owner}", $headers)->assertForbidden();
    attack('PATCH', "/api/v1/project-workspaces/{$workspace}", $headers, ['name' => 'Taken over'])->assertForbidden();
    attack('POST', '/api/v1/project-workspaces', $headers, ['code' => 'MINE', 'name' => 'Mine'])->assertForbidden();
    // A filter only narrows: it never lists a workspace the scope does not reach.
    $listed = attack('GET', '/api/v1/project-workspaces?filter[code]=TARGET', $headers)->assertOk();
    expect($listed->json('meta.total'))->toBe($role === null ? 0 : 1);

    expect(attackWorkspaceState())->toBe($before);
})->with(['MEMBER' => 'MEMBER', 'VIEWER' => 'VIEWER', 'not in it' => null])->group('sec', 'scope');

it('does not put in a person whose membership of the tenant is suspended, invited or ended', function (string $state) {
    $world = attackWorld();
    $workspace = Fx::workspace($world['a'], 'MINE');
    $user = (string) User::factory()->create()->id;
    Fx::membership($world['a'], $user, $state === 'ended' ? 'ACTIVE' : $state, deleted: $state === 'ended');
    $before = attackWorkspaceState();

    attack('POST', "/api/v1/project-workspaces/{$workspace}/members", $world['headers'], ['user_id' => $user, 'role' => 'OWNER'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'workspace_member_not_found');

    expect(attackWorkspaceState())->toBe($before);
})->with(['SUSPENDED', 'INVITED', 'ended'])->group('sec', 'tenant');

it('does not let the last active owner be taken away by another spelling of the id, a second way in or a stand-in', function () {
    $world = attackWorld();
    $workspace = Fx::workspace($world['a'], 'MINE');
    $owner = (string) $world['aMember']->id;
    Fx::workspaceMember($world['a'], $workspace, attackTenantUser($world['a'], $owner), 'OWNER');
    // A second owner who is suspended does not stand in for the active one.
    $suspended = (string) User::factory()->create()->id;
    Fx::workspaceMember($world['a'], $workspace, Fx::membership($world['a'], $suspended, 'SUSPENDED'), 'OWNER');
    $uri = "/api/v1/project-workspaces/{$workspace}/members";
    $before = attackWorkspaceState();

    attack('DELETE', "{$uri}/".strtoupper($owner), $world['headers'])->assertStatus(409)->assertJsonPath('error.code', 'workspace_last_owner');
    attack('PATCH', "{$uri}/".strtoupper($owner), $world['headers'], ['role' => 'VIEWER'])->assertStatus(409);
    // Adding them again with a lower role does not overwrite the row.
    attack('POST', $uri, $world['headers'], ['user_id' => $owner, 'role' => 'VIEWER'])->assertStatus(409)->assertJsonPath('error.code', 'workspace_member_exists');
    // SQL in the address is a user id that is not there.
    attack('DELETE', "{$uri}/".urlencode("' OR '1'='1"), $world['headers'])->assertNotFound();

    expect(attackWorkspaceState())->toBe($before);
})->group('sec');

it('treats SQL in the fields of a project workspace and of a member as plain text', function (array $body, int $status) {
    $world = attackWorld();

    $response = attack('POST', '/api/v1/project-workspaces', $world['headers'], $body)->assertStatus($status);

    if ($status === 201) {
        expect(Fx::db()->table('workspaces')->where('id', $response->json('data.id'))->value('name'))->toBe($body['name']);
    }
    $workspace = Fx::workspace($world['a'], 'SQL');
    attack('POST', "/api/v1/project-workspaces/{$workspace}/members", $world['headers'], ['user_id' => "' OR '1'='1", 'role' => 'OWNER'])->assertUnprocessable();
    attack('POST', "/api/v1/project-workspaces/{$workspace}/members", $world['headers'], ['user_id' => (string) $world['aMember']->id, 'role' => "OWNER' --"])->assertUnprocessable();
    expect(Fx::db()->table('workspace_members')->where('workspace_id', $workspace)->count())->toBe(0)
        ->and(Fx::db()->table('workspaces')->count())->toBe($status === 201 ? 2 : 1);
})->with([
    'in the name' => [['code' => 'SQL-N', 'name' => "x'); DROP TABLE workspaces;--"], 201],
    'in the description' => [['code' => 'SQL-D', 'name' => 'X', 'description' => "' OR '1'='1"], 201],
    'in the code' => [['code' => "X' OR '1'='1", 'name' => 'X'], 422],
])->group('sec');

// --- Projects (task P3-02, step 2.5) ------------------------------------------------------------------------------

/**
 * The project data of every tenant, to compare before and after an attack.
 *
 * @return array<string, string>
 */
function attackProjectState(): array
{
    return [
        'projects' => Fx::db()->table('projects')->orderBy('id')->get(['id', 'tenant_id', 'workspace_id', 'code', 'name', 'description', 'status', 'status_before_archive', 'created_by', 'deleted_at'])->toJson(),
        'project_members' => Fx::db()->table('project_members')->orderBy('project_id')->orderBy('tenant_user_id')->get()->toJson(),
    ];
}

it('does not let a forged tenant header reach a project of another tenant, for a read or a write', function () {
    $world = attackWorld();
    $workspace = Fx::workspace($world['a'], 'MINE');
    $mine = Fx::project($world['a'], $workspace, 'MINE', 'ACTIVE');
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
    $before = attackProjectState();

    attack('GET', '/api/v1/projects', $forged)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
    attack('GET', "/api/v1/projects/{$mine}", $forged)->assertForbidden();
    attack('PATCH', "/api/v1/projects/{$mine}", $forged, ['name' => 'Hijacked'])->assertForbidden();
    attack('POST', "/api/v1/projects/{$mine}/archive", $forged)->assertForbidden();
    attack('DELETE', "/api/v1/projects/{$mine}", $forged)->assertForbidden();
    attack('POST', "/api/v1/projects/{$mine}/members", $forged, ['user_id' => (string) $world['bMember']->id, 'role' => 'MANAGER'])->assertForbidden();
    attack('POST', '/api/v1/projects', $forged, ['workspace_id' => $workspace, 'code' => 'PLANTED', 'name' => 'Planted'])->assertForbidden();

    expect(attackProjectState())->toBe($before);
})->group('sec', 'tenant');

it('does not make a project in a workspace of another tenant, nor put a person of another tenant in one', function () {
    $world = attackWorld();
    $theirs = Fx::workspace($world['b'], 'THEIRS');
    $mine = Fx::workspace($world['a'], 'MINE');
    Fx::workspaceMember($world['a'], $mine, attackTenantUser($world['a'], (string) $world['aMember']->id), 'MEMBER');
    $project = Fx::project($world['a'], $mine, 'MINE');
    $theirProject = Fx::project($world['b'], $theirs, 'THEIRS');
    $before = attackProjectState();

    attack('POST', '/api/v1/projects', $world['headers'], ['workspace_id' => $theirs, 'code' => 'X', 'name' => 'X'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'workspace_not_found');
    attack('POST', "/api/v1/projects/{$project}/members", $world['headers'], ['user_id' => (string) $world['bMember']->id, 'role' => 'MEMBER'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'project_member_not_in_workspace');
    attack('GET', "/api/v1/projects/{$theirProject}/members", $world['headers'])->assertNotFound();

    expect(attackProjectState())->toBe($before);
})->group('sec', 'tenant');

it('does not let a client set the tenant, the id, the status, what it goes back to, the creator or the deletion of a project', function () {
    $world = attackWorld();
    $workspace = Fx::workspace($world['a'], 'MINE');
    $id = (string) Str::uuid();
    $aMember = (string) $world['aMember']->id;

    attack('POST', '/api/v1/projects', $world['headers'], [
        'workspace_id' => $workspace, 'code' => 'SNEAK', 'name' => 'Sneaky', 'id' => $id, 'tenant_id' => $world['b'],
        'status' => 'COMPLETED', 'status_before_archive' => 'ACTIVE', 'created_by' => $aMember, 'deleted_at' => now()->toIso8601String(),
    ])->assertCreated();

    $row = Fx::db()->table('projects')->where('code', 'SNEAK')->sole();
    expect($row->tenant_id)->toBe($world['a'])
        ->and($row->id)->not->toBe($id)
        ->and($row->status)->toBe('PLANNED')
        ->and($row->status_before_archive)->toBeNull()
        ->and($row->created_by)->toBe((string) $world['attacker']->id)
        ->and($row->deleted_at)->toBeNull();

    // A change names neither the status nor what it goes back to, and carries nothing it does not take.
    attack('PATCH', "/api/v1/projects/{$row->id}", $world['headers'], ['name' => 'Renamed', 'status_before_archive' => 'ACTIVE', 'created_by' => $aMember, 'tenant_id' => $world['b']])->assertOk();
    attack('PATCH', "/api/v1/projects/{$row->id}", $world['headers'], ['name' => 'Again', 'status' => 'COMPLETED'])->assertUnprocessable();
    // Archiving takes no body: what it goes back to is the status it leaves.
    attack('POST', "/api/v1/projects/{$row->id}/archive", $world['headers'], ['status_before_archive' => 'COMPLETED', 'status' => 'ACTIVE'])->assertOk();

    $after = Fx::db()->table('projects')->where('id', $row->id)->sole();
    expect($after->tenant_id)->toBe($world['a'])
        ->and($after->created_by)->toBe((string) $world['attacker']->id)
        ->and($after->status)->toBe('ARCHIVED')
        ->and($after->status_before_archive)->toBe('PLANNED');
})->group('sec', 'tenant');

it('does not change the people of an archived project, whichever way in', function () {
    $world = attackWorld();
    $workspace = Fx::workspace($world['a'], 'MINE');
    $memberTu = attackTenantUser($world['a'], (string) $world['aMember']->id);
    Fx::workspaceMember($world['a'], $workspace, $memberTu, 'MEMBER');
    $project = Fx::project($world['a'], $workspace, 'OLD', 'ARCHIVED', 'COMPLETED');
    Fx::projectMember($world['a'], $project, $memberTu, 'MEMBER');
    $uri = "/api/v1/projects/{$project}/members";
    $before = attackProjectState();

    attack('POST', $uri, $world['headers'], ['user_id' => (string) $world['aMember']->id, 'role' => 'MANAGER'])->assertStatus(409);
    attack('PATCH', "{$uri}/{$world['aMember']->id}", $world['headers'], ['role' => 'MANAGER'])->assertStatus(409)->assertJsonPath('error.code', 'project_archived');
    attack('PATCH', "{$uri}/".strtoupper((string) $world['aMember']->id), $world['headers'], ['role' => 'MANAGER'])->assertStatus(409);
    attack('DELETE', "{$uri}/{$world['aMember']->id}", $world['headers'])->assertStatus(409)->assertJsonPath('error.code', 'project_archived');
    attack('PATCH', "/api/v1/projects/{$project}", $world['headers'], ['name' => 'Hijacked'])->assertStatus(409);

    expect(attackProjectState())->toBe($before);
})->group('sec');

it('does not put in a person who is outside the workspace, or whose membership of the tenant is suspended, invited or ended', function (string $state) {
    $world = attackWorld();
    $workspace = Fx::workspace($world['a'], 'MINE');
    $project = Fx::project($world['a'], $workspace, 'P');
    $user = (string) User::factory()->create()->id;
    $tu = Fx::membership($world['a'], $user, in_array($state, ['SUSPENDED', 'INVITED'], true) ? $state : 'ACTIVE', deleted: $state === 'ended');
    if ($state !== 'outside the workspace') {
        Fx::workspaceMember($world['a'], $workspace, $tu, 'MEMBER');
    }
    $before = attackProjectState();

    attack('POST', "/api/v1/projects/{$project}/members", $world['headers'], ['user_id' => $user, 'role' => 'MANAGER'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'project_member_not_in_workspace');

    expect(attackProjectState())->toBe($before);
})->with(['outside the workspace', 'SUSPENDED', 'INVITED', 'ended'])->group('sec', 'tenant');

it('does not let someone who is not MANAGER of a project raise themself or others with PARTICIPANT scope', function (string $who) {
    $a = Fx::tenant();
    $grants = array_fill_keys(['project.create', 'project.view', 'project.update', 'project.delete', 'project.manage_members'], 'PARTICIPANT');
    $climber = ScopeFixtures::person($a, null, $grants);
    $headers = ['Authorization' => 'Bearer '.ScopeFixtures::token($climber), 'X-Tenant-ID' => $a];
    $workspace = Fx::workspace($a, 'WS');
    $climberTu = attackTenantUser($a, (string) $climber->id);
    Fx::workspaceMember($a, $workspace, $climberTu, $who === 'workspace VIEWER' ? 'VIEWER' : 'MEMBER');
    $project = Fx::project($a, $workspace, 'TARGET', 'ACTIVE');
    if ($who !== 'workspace VIEWER') {
        Fx::projectMember($a, $project, $climberTu, $who === 'project VIEWER' ? 'VIEWER' : 'MEMBER');
    }
    $manager = (string) User::factory()->create()->id;
    $managerTu = Fx::membership($a, $manager);
    Fx::workspaceMember($a, $workspace, $managerTu, 'MEMBER');
    Fx::projectMember($a, $project, $managerTu, 'MANAGER');
    $before = attackProjectState();

    attack('PATCH', "/api/v1/projects/{$project}/members/{$climber->id}", $headers, ['role' => 'MANAGER'])->assertForbidden();
    attack('POST', "/api/v1/projects/{$project}/members", $headers, ['user_id' => (string) $climber->id, 'role' => 'MANAGER'])->assertForbidden();
    attack('PATCH', "/api/v1/projects/{$project}/members/{$manager}", $headers, ['role' => 'VIEWER'])->assertForbidden();
    attack('DELETE', "/api/v1/projects/{$project}/members/{$manager}", $headers)->assertForbidden();
    attack('PATCH', "/api/v1/projects/{$project}", $headers, ['name' => 'Taken over'])->assertForbidden();
    attack('POST', "/api/v1/projects/{$project}/archive", $headers)->assertForbidden();
    attack('DELETE', "/api/v1/projects/{$project}", $headers)->assertForbidden();
    // A filter only narrows: it never lists a project the scope does not reach.
    expect(attack('GET', '/api/v1/projects?filter[code]=TARGET', $headers)->assertOk()->json('meta.total'))->toBe($who === 'workspace VIEWER' ? 0 : 1);

    expect(attackProjectState())->toBe($before);
})->with(['project MEMBER', 'project VIEWER', 'workspace VIEWER'])->group('sec', 'scope');

it('treats SQL in the fields, the filters and the address of a project as plain text', function (array $body, int $status) {
    $world = attackWorld();
    $workspace = Fx::workspace($world['a'], 'MINE');

    $response = attack('POST', '/api/v1/projects', $world['headers'], ['workspace_id' => $workspace] + $body)->assertStatus($status);

    if ($status === 201) {
        expect(Fx::db()->table('projects')->where('id', $response->json('data.id'))->value('name'))->toBe($body['name']);
    }
    attack('GET', '/api/v1/projects?filter[name]='.urlencode("' OR '1'='1"), $world['headers'])->assertOk()->assertJsonCount(0, 'data');
    attack('GET', '/api/v1/projects?filter[status]='.urlencode("ACTIVE' OR '1'='1"), $world['headers'])->assertUnprocessable();
    attack('GET', '/api/v1/projects/'.urlencode("' OR '1'='1"), $world['headers'])->assertNotFound();
    attack('POST', '/api/v1/projects', $world['headers'], ['workspace_id' => "' OR '1'='1", 'code' => 'X', 'name' => 'X'])->assertUnprocessable();
    expect(Fx::db()->table('projects')->count())->toBe($status === 201 ? 1 : 0);
})->with([
    'in the name' => [['code' => 'SQL-N', 'name' => "x'); DROP TABLE projects;--"], 201],
    'in the description' => [['code' => 'SQL-D', 'name' => 'X', 'description' => "' OR '1'='1"], 201],
    'in the code' => [['code' => "X' OR '1'='1", 'name' => 'X'], 422],
])->group('sec');

// --- Tasks and labels (task P3-03, step 3.5) ----------------------------------------------------------------------

/**
 * The task data of every tenant, to compare before and after an attack.
 *
 * @return array<string, string>
 */
function attackTaskState(): array
{
    return [
        'tasks' => Fx::db()->table('tasks')->orderBy('id')->get()->toJson(),
        'project_columns' => Fx::db()->table('project_columns')->orderBy('id')->get()->toJson(),
        'project_labels' => Fx::db()->table('project_labels')->orderBy('id')->get()->toJson(),
        'task_labels' => Fx::db()->table('task_labels')->orderBy('task_id')->orderBy('label_id')->get()->toJson(),
        'sprints' => Fx::db()->table('sprints')->orderBy('id')->get()->toJson(),
        'sprint_task_events' => Fx::db()->table('sprint_task_events')->orderBy('id')->get()->toJson(),
        'numbers' => Fx::db()->table('projects')->orderBy('id')->get(['id', 'next_task_number'])->toJson(),
    ];
}

it('does not let a forged tenant header reach a task or a label of another tenant, for a read or a write', function () {
    $world = attackWorld();
    $project = Fx::project($world['b'], Fx::workspace($world['b'], 'THEIRS'), 'THEIRS', 'ACTIVE');
    $task = Fx::task($world['b'], $project, ['title' => ATTACK_SECRET]);
    $label = Fx::projectLabel($world['b'], $project);
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
    $before = attackTaskState();

    foreach ([
        ['GET', '/api/v1/tasks', []],
        ['GET', "/api/v1/tasks/{$task}", []],
        ['POST', '/api/v1/tasks', ['project_id' => $project, 'title' => 'Planted']],
        ['PATCH', "/api/v1/tasks/{$task}", ['title' => 'Hijacked', 'label_ids' => [$label]]],
        ['POST', "/api/v1/tasks/{$task}/status", ['status' => 'DONE']],
        ['DELETE', "/api/v1/tasks/{$task}", []],
        ['GET', "/api/v1/projects/{$project}/labels", []],
        ['POST', "/api/v1/projects/{$project}/labels", ['name' => 'planted', 'color' => '#000000']],
        ['PATCH', "/api/v1/projects/{$project}/labels/{$label}", ['name' => 'hijacked']],
        ['DELETE', "/api/v1/projects/{$project}/labels/{$label}", []],
    ] as [$method, $uri, $body]) {
        $response = attack($method, $uri, $forged, $body)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
        expect((string) json_encode($response->json()))->not->toContain(ATTACK_SECRET);
    }

    expect(attackTaskState())->toBe($before);
})->group('sec', 'tenant');

it('does not take a project, a parent, a label or a person of another tenant for a task', function () {
    $world = attackWorld();
    $mine = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $task = Fx::task($world['a'], $mine);
    $theirs = Fx::project($world['b'], Fx::workspace($world['b'], 'THEIRS'), 'THEIRS', 'ACTIVE');
    $theirTask = Fx::task($world['b'], $theirs);
    $theirLabel = Fx::projectLabel($world['b'], $theirs);
    Fx::projectMember($world['b'], $theirs, attackTenantUser($world['b'], (string) $world['bMember']->id), 'MEMBER');
    $before = attackTaskState();

    foreach ([
        'project_not_found' => ['project_id' => $theirs],
        'task_parent_invalid' => ['project_id' => $mine, 'parent_task_id' => $theirTask],
        'task_label_invalid' => ['project_id' => $mine, 'label_ids' => [$theirLabel]],
        'task_assignee_invalid' => ['project_id' => $mine, 'assignee_id' => (string) $world['bMember']->id],
    ] as $code => $body) {
        attack('POST', '/api/v1/tasks', $world['headers'], ['title' => 'X'] + $body)->assertUnprocessable()->assertJsonPath('error.code', $code);
    }
    attack('PATCH', "/api/v1/tasks/{$task}", $world['headers'], ['label_ids' => [$theirLabel]])->assertUnprocessable();
    attack('PATCH', "/api/v1/tasks/{$task}", $world['headers'], ['assignee_id' => (string) $world['bMember']->id])->assertUnprocessable();
    foreach (["filter[project_id]={$theirs}", "filter[parent_task_id]={$theirTask}", "filter[label_id]={$theirLabel}"] as $query) {
        attack('GET', "/api/v1/tasks?{$query}", $world['headers'])->assertOk()->assertJsonPath('meta.total', 0);
    }

    expect(attackTaskState())->toBe($before);
})->group('sec', 'tenant');

it('does not let a client set the tenant, the id, the number, the code, the creator or the deletion of a task or a label', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $id = (string) Str::uuid();
    $smuggled = [
        'id' => $id, 'tenant_id' => $world['b'], 'number' => 99, 'created_by' => (string) $world['aMember']->id,
        'assignee_tenant_user_id' => attackTenantUser($world['a'], (string) $world['aMember']->id), 'deleted_at' => now()->toIso8601String(),
    ];

    $task = (string) attack('POST', '/api/v1/tasks', $world['headers'], ['project_id' => $project, 'title' => 'Sneaky', 'status' => 'DONE', 'code' => 'X-99'] + $smuggled)->assertCreated()->json('data.id');
    attack('PATCH', "/api/v1/tasks/{$task}", $world['headers'], ['title' => 'Renamed'] + $smuggled)->assertOk();
    $row = Fx::db()->table('tasks')->sole();
    expect([$row->id !== $id, $row->tenant_id, $row->number, $row->code, $row->status, $row->title, $row->created_by, $row->assignee_tenant_user_id, $row->deleted_at])
        ->toBe([true, $world['a'], 1, 'MINE-1', 'TODO', 'Renamed', (string) $world['attacker']->id, null, null]);

    $other = Fx::project($world['a'], Fx::workspace($world['a'], 'OTHER'), 'OTHER', 'ACTIVE');
    $label = (string) attack('POST', "/api/v1/projects/{$project}/labels", $world['headers'], ['name' => 'bug', 'color' => '#000000', 'id' => $id, 'tenant_id' => $world['b'], 'project_id' => $other])->assertCreated()->json('data.id');
    attack('PATCH', "/api/v1/projects/{$project}/labels/{$label}", $world['headers'], ['name' => 'defect', 'tenant_id' => $world['b'], 'project_id' => $other])->assertOk();
    $row = Fx::db()->table('project_labels')->sole();
    expect([$row->id !== $id, $row->tenant_id, $row->project_id, $row->name])->toBe([true, $world['a'], $project, 'defect']);
})->group('sec', 'tenant');

it('does not let someone below their role change tasks or labels, whatever scope of task.* below TENANT they hold', function (string $who, string $scope) {
    $a = Fx::tenant();
    $grants = array_fill_keys(['task.create', 'task.view', 'task.update', 'task.delete'], $scope) + ['project.view' => 'PARTICIPANT', 'project.update' => 'PARTICIPANT'];
    $climber = ScopeFixtures::person($a, null, $grants);
    $headers = ['Authorization' => 'Bearer '.ScopeFixtures::token($climber), 'X-Tenant-ID' => $a];
    $tu = attackTenantUser($a, (string) $climber->id);
    $workspace = Fx::workspace($a, 'WS');
    $project = Fx::project($a, $workspace, 'TARGET', 'ACTIVE');
    if ($who === 'project VIEWER') {
        Fx::projectMember($a, $project, $tu, 'VIEWER');
    }
    if ($who === 'workspace MEMBER') {
        Fx::workspaceMember($a, $workspace, $tu, 'MEMBER');
    }
    $label = Fx::projectLabel($a, $project);
    // Even a task made by them and given to them, from the time they had a role.
    $task = Fx::task($a, $project, ['created_by' => (string) $climber->id, 'assignee_tenant_user_id' => $tu]);
    $before = attackTaskState();

    attack('POST', '/api/v1/tasks', $headers, ['project_id' => $project, 'title' => 'Mine', 'parent_task_id' => $task])->assertForbidden();
    attack('PATCH', "/api/v1/tasks/{$task}", $headers, ['label_ids' => [$label]])->assertForbidden();
    attack('POST', "/api/v1/tasks/{$task}/status", $headers, ['status' => 'DONE'])->assertForbidden();
    attack('DELETE', "/api/v1/tasks/{$task}", $headers)->assertForbidden();
    attack('POST', "/api/v1/projects/{$project}/labels", $headers, ['name' => 'x', 'color' => '#000000'])->assertForbidden();
    attack('DELETE', "/api/v1/projects/{$project}/labels/{$label}", $headers)->assertForbidden();
    expect(attack('GET', "/api/v1/tasks?filter[project_id]={$project}", $headers)->assertOk()->json('meta.total'))->toBe($who === 'project VIEWER' ? 1 : 0);

    expect(attackTaskState())->toBe($before);
})->with(['project VIEWER', 'workspace MEMBER', 'outsider'])->with(['OWN', 'PARTICIPANT'])->group('sec', 'scope');

it('treats SQL in the fields, the filters and the address of a task and a label as plain text', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $sql = "x'); DROP TABLE tasks;--";
    $or = "' OR '1'='1";

    $task = attack('POST', '/api/v1/tasks', $world['headers'], ['project_id' => $project, 'title' => $sql, 'description' => $or])->assertCreated();
    $label = attack('POST', "/api/v1/projects/{$project}/labels", $world['headers'], ['name' => $sql, 'color' => '#000000'])->assertCreated();
    expect($task->json('data.title'))->toBe($sql)->and($task->json('data.description'))->toBe($or)->and($label->json('data.name'))->toBe($sql);

    attack('GET', '/api/v1/tasks?filter[q]='.urlencode("nothing{$or}"), $world['headers'])->assertOk()->assertJsonCount(0, 'data');
    foreach (['project_id', 'parent_task_id', 'label_id', 'assignee_id', 'created_by', 'status', 'priority'] as $filter) {
        attack('GET', "/api/v1/tasks?filter[{$filter}]=".urlencode($or), $world['headers'])->assertUnprocessable();
    }
    attack('GET', '/api/v1/tasks?sort='.urlencode('title; DROP TABLE tasks'), $world['headers'])->assertUnprocessable();
    attack('GET', '/api/v1/tasks/'.urlencode($or), $world['headers'])->assertNotFound();
    attack('PATCH', "/api/v1/projects/{$project}/labels/".urlencode($or), $world['headers'], ['name' => 'x'])->assertNotFound();
    foreach ([['project_id' => $or], ['parent_task_id' => $or], ['label_ids' => [$or]], ['assignee_id' => $or]] as $body) {
        attack('POST', '/api/v1/tasks', $world['headers'], $body + ['project_id' => $project, 'title' => 'X'])->assertUnprocessable();
    }
    expect(Fx::db()->table('tasks')->count())->toBe(1);
})->group('sec');

// --- The Kanban board (task P3-04, step 4.4) ----------------------------------------------------------------------

it('does not let a forged tenant header reach a column or a card of another tenant, for a read or a write', function () {
    $world = attackWorld();
    $project = Fx::project($world['b'], Fx::workspace($world['b'], 'THEIRS'), 'THEIRS', 'ACTIVE');
    $task = Fx::task($world['b'], $project, ['title' => ATTACK_SECRET]);
    $column = Fx::projectColumn($world['b'], $project, ATTACK_SECRET);
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
    $before = attackTaskState();

    foreach ([
        ['GET', "/api/v1/projects/{$project}/columns", []],
        ['POST', "/api/v1/projects/{$project}/columns", ['name' => 'planted', 'status' => 'TODO']],
        ['PUT', "/api/v1/projects/{$project}/columns/order", ['column_ids' => [$column]]],
        ['PATCH', "/api/v1/projects/{$project}/columns/{$column}", ['name' => 'hijacked']],
        ['DELETE', "/api/v1/projects/{$project}/columns/{$column}", []],
        ['POST', "/api/v1/tasks/{$task}/move", ['column_id' => $column, 'after_task_id' => null, 'board_version' => 1]],
    ] as [$method, $uri, $body]) {
        $response = attack($method, $uri, $forged, $body)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
        expect((string) json_encode($response->json()))->not->toContain(ATTACK_SECRET);
    }

    expect(attackTaskState())->toBe($before);
})->group('sec', 'tenant');

it('does not take a column or a card of another tenant for a move, an order or a deletion', function () {
    $world = attackWorld();
    $mine = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $task = Fx::task($world['a'], $mine);
    $spare = Fx::projectColumn($world['a'], $mine, 'spare');
    $theirs = Fx::project($world['b'], Fx::workspace($world['b'], 'THEIRS'), 'THEIRS', 'ACTIVE');
    $theirTask = Fx::task($world['b'], $theirs);
    $theirColumn = (string) Fx::columnOf($theirs, 'TODO');
    $ids = Fx::db()->table('project_columns')->where('project_id', $mine)->orderBy('position')->pluck('id')->all();
    $before = attackTaskState();
    $move = fn (array $body) => attack('POST', "/api/v1/tasks/{$task}/move", $world['headers'], $body + ['column_id' => $spare, 'after_task_id' => null, 'board_version' => 1]);

    $move(['column_id' => $theirColumn])->assertUnprocessable()->assertJsonPath('error.code', 'task_column_invalid');
    $move(['after_task_id' => $theirTask])->assertUnprocessable()->assertJsonPath('error.code', 'task_anchor_invalid');
    attack('PUT', "/api/v1/projects/{$mine}/columns/order", $world['headers'], ['column_ids' => [$theirColumn, ...array_slice($ids, 1)]])->assertConflict()->assertJsonPath('error.code', 'project_columns_changed');
    attack('DELETE', "/api/v1/projects/{$mine}/columns/{$spare}?target_column_id={$theirColumn}", $world['headers'])->assertUnprocessable()->assertJsonPath('error.code', 'project_column_target_invalid');
    attack('PATCH', "/api/v1/projects/{$mine}/columns/{$theirColumn}", $world['headers'], ['name' => 'x'])->assertNotFound();
    attack('GET', "/api/v1/tasks?filter[column_id]={$theirColumn}", $world['headers'])->assertOk()->assertJsonPath('meta.total', 0);

    expect(attackTaskState())->toBe($before);
})->group('sec', 'tenant');

it('does not let a client set the tenant, the project, the id or the place of a column or a task by hand', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $other = Fx::project($world['a'], Fx::workspace($world['a'], 'OTHER'), 'OTHER', 'ACTIVE');
    $id = (string) Str::uuid();
    $todo = Fx::columnOf($project, 'TODO');
    $smuggled = ['id' => $id, 'tenant_id' => $world['b'], 'project_id' => $other];

    $column = (string) attack('POST', "/api/v1/projects/{$project}/columns", $world['headers'], ['name' => 'Released', 'status' => 'DONE', 'position' => 1] + $smuggled)->assertCreated()->json('data.id');
    attack('PATCH', "/api/v1/projects/{$project}/columns/{$column}", $world['headers'], ['name' => 'Shipped'] + $smuggled)->assertOk();
    $row = Fx::db()->table('project_columns')->where('id', $column)->sole();
    expect([$column !== $id, $row->tenant_id, $row->project_id, $row->name, $row->position])->toBe([true, $world['a'], $project, 'Shipped', 6]);

    $place = ['column_id' => $column, 'position' => 7, 'board_version' => 50];
    $task = (string) attack('POST', '/api/v1/tasks', $world['headers'], ['project_id' => $project, 'title' => 'Sneaky'] + $place)->assertCreated()->json('data.id');
    attack('PATCH', "/api/v1/tasks/{$task}", $world['headers'], ['title' => 'Renamed'] + $place)->assertOk();
    $row = Fx::db()->table('tasks')->where('id', $task)->sole();
    expect([$row->column_id, $row->status, $row->position, $row->board_version, $row->title])->toBe([$todo, 'TODO', 1024, 1, 'Renamed']);

    // A move takes the place it is told and nothing else.
    attack('POST', "/api/v1/tasks/{$task}/move", $world['headers'], ['column_id' => $column, 'after_task_id' => null, 'board_version' => 1, 'position' => 7, 'status' => 'CANCELLED', 'title' => 'Hijacked'] + $smuggled)->assertOk();
    $row = Fx::db()->table('tasks')->where('id', $task)->sole();
    expect([$row->tenant_id, $row->project_id, $row->column_id, $row->status, $row->position, $row->title])->toBe([$world['a'], $project, $column, 'DONE', 1024, 'Renamed']);
})->group('sec', 'tenant');

it('does not let someone below their role change columns or move cards, whatever scope of task.* below TENANT they hold', function (string $who, string $scope) {
    $a = Fx::tenant();
    $climber = ScopeFixtures::person($a, null, ['task.view' => $scope, 'task.update' => $scope, 'project.view' => 'PARTICIPANT', 'project.update' => 'PARTICIPANT']);
    $headers = ['Authorization' => 'Bearer '.ScopeFixtures::token($climber), 'X-Tenant-ID' => $a];
    $tu = attackTenantUser($a, (string) $climber->id);
    $workspace = Fx::workspace($a, 'WS');
    $project = Fx::project($a, $workspace, 'TARGET', 'ACTIVE');
    if ($who !== 'outsider' && $who !== 'workspace MEMBER') {
        Fx::projectMember($a, $project, $tu, $who === 'project VIEWER' ? 'VIEWER' : 'MEMBER');
    }
    if ($who === 'workspace MEMBER') {
        Fx::workspaceMember($a, $workspace, $tu, 'MEMBER');
    }
    // Even a task made by them and given to them, from the time they had a role.
    $task = Fx::task($a, $project, ['created_by' => (string) $climber->id, 'assignee_tenant_user_id' => $tu]);
    $spare = Fx::projectColumn($a, $project, 'spare');
    $columns = "/api/v1/projects/{$project}/columns";
    $before = attackTaskState();

    attack('POST', $columns, $headers, ['name' => 'x', 'status' => 'TODO'])->assertForbidden();
    attack('PUT', "{$columns}/order", $headers, ['column_ids' => Fx::db()->table('project_columns')->where('project_id', $project)->pluck('id')->all()])->assertForbidden();
    attack('PATCH', "{$columns}/{$spare}", $headers, ['name' => 'x'])->assertForbidden();
    attack('DELETE', "{$columns}/{$spare}", $headers)->assertForbidden();
    // A MEMBER of the project may move cards, but not change the board.
    if ($who !== 'project MEMBER') {
        attack('POST', "/api/v1/tasks/{$task}/move", $headers, ['column_id' => $spare, 'after_task_id' => null, 'board_version' => 1])->assertForbidden();
    }

    expect(attackTaskState())->toBe($before);
})->with(['project MEMBER', 'project VIEWER', 'workspace MEMBER', 'outsider'])->with(['OWN', 'PARTICIPANT'])->group('sec', 'scope');

it('treats SQL in the names, the ids and the filters of the board as plain text', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $task = Fx::task($world['a'], $project);
    $columns = "/api/v1/projects/{$project}/columns";
    $sql = "x'); DROP TABLE tasks;--";
    $or = "' OR '1'='1";

    $column = attack('POST', $columns, $world['headers'], ['name' => $sql, 'status' => 'DONE'])->assertCreated();
    expect($column->json('data.name'))->toBe($sql);
    $before = attackTaskState();

    // The ids of an order reach the database as one array literal: nothing but ids may get that far.
    foreach (['{'.$or.'}', "0198a1c2-0000-7000-8000-000000000001,{$or}", '}'] as $id) {
        attack('PUT', "{$columns}/order", $world['headers'], ['column_ids' => [$id]])->assertUnprocessable();
    }
    attack('PATCH', "{$columns}/".urlencode($or), $world['headers'], ['name' => 'x'])->assertNotFound();
    attack('DELETE', "{$columns}/{$column->json('data.id')}?target_column_id=".urlencode($or), $world['headers'])->assertUnprocessable();
    attack('GET', "{$columns}?sort=".urlencode('position; DROP TABLE tasks'), $world['headers'])->assertUnprocessable();
    attack('GET', '/api/v1/tasks?filter[column_id]='.urlencode($or), $world['headers'])->assertUnprocessable();
    foreach (['column_id' => $or, 'after_task_id' => $or, 'board_version' => '1 OR 1=1'] as $field => $value) {
        attack('POST', "/api/v1/tasks/{$task}/move", $world['headers'], [$field => $value] + ['column_id' => $column->json('data.id'), 'after_task_id' => null, 'board_version' => 1])->assertUnprocessable();
    }
    expect(attackTaskState())->toBe($before);
})->group('sec');

// --- Sprints (task P3-05, step 5.5) -------------------------------------------------------------------------------

it('does not let a forged tenant header reach a sprint of another tenant, for a read or a write', function () {
    $world = attackWorld();
    $project = Fx::project($world['b'], Fx::workspace($world['b'], 'THEIRS'), 'THEIRS', 'ACTIVE');
    $sprint = Fx::sprint($world['b'], $project, status: 'ACTIVE');
    $next = Fx::sprint($world['b'], $project);
    Fx::db()->table('sprints')->update(['name' => ATTACK_SECRET]);
    $task = Fx::task($world['b'], $project, ['sprint_id' => $sprint]);
    Fx::sprintTaskEvent($world['b'], $project, $sprint, $task);
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
    $sprints = "/api/v1/projects/{$project}/sprints";
    $before = attackTaskState();

    foreach ([
        ['GET', $sprints, []],
        ['POST', $sprints, ['name' => 'planted', 'start_date' => '2028-01-01', 'end_date' => '2028-01-10']],
        ['GET', "{$sprints}/{$sprint}", []],
        ['PATCH', "{$sprints}/{$sprint}", ['name' => 'hijacked']],
        ['DELETE', "{$sprints}/{$next}", []],
        ['GET', "{$sprints}/{$sprint}/burndown", []],
        ['POST', "{$sprints}/{$next}/start", []],
        ['POST', "{$sprints}/{$sprint}/complete", ['target_sprint_id' => null]],
        ['PATCH', "/api/v1/tasks/{$task}", ['sprint_id' => null]],
    ] as [$method, $uri, $body]) {
        $response = attack($method, $uri, $forged, $body)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
        expect((string) json_encode($response->json()))->not->toContain(ATTACK_SECRET);
    }

    expect(attackTaskState())->toBe($before);
})->group('sec', 'tenant');

it('does not take a sprint of another tenant for a task, a filter or a completion, nor find one in a project of its own', function () {
    $world = attackWorld();
    $mine = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $running = Fx::sprint($world['a'], $mine, status: 'ACTIVE');
    $task = Fx::task($world['a'], $mine, ['sprint_id' => $running]);
    $theirs = Fx::project($world['b'], Fx::workspace($world['b'], 'THEIRS'), 'THEIRS', 'ACTIVE');
    $theirSprint = Fx::sprint($world['b'], $theirs);
    Fx::task($world['b'], $theirs, ['sprint_id' => $theirSprint]);
    $sprints = "/api/v1/projects/{$mine}/sprints";
    $before = attackTaskState();

    attack('POST', '/api/v1/tasks', $world['headers'], ['project_id' => $mine, 'title' => 'x', 'sprint_id' => $theirSprint])->assertUnprocessable()->assertJsonPath('error.code', 'task_sprint_invalid');
    attack('PATCH', "/api/v1/tasks/{$task}", $world['headers'], ['sprint_id' => $theirSprint])->assertUnprocessable()->assertJsonPath('error.code', 'task_sprint_invalid');
    attack('POST', "{$sprints}/{$running}/complete", $world['headers'], ['target_sprint_id' => $theirSprint])->assertUnprocessable()->assertJsonPath('error.code', 'sprint_target_invalid');
    attack('GET', "/api/v1/tasks?filter[sprint_id]={$theirSprint}", $world['headers'])->assertOk()->assertJsonPath('meta.total', 0);
    // Under a project of one's own, and under theirs.
    foreach ([$sprints, "/api/v1/projects/{$theirs}/sprints"] as $base) {
        foreach ([['GET', '', []], ['PATCH', '', ['name' => 'x']], ['DELETE', '', []], ['GET', '/burndown', []], ['POST', '/start', []], ['POST', '/complete', ['target_sprint_id' => null]]] as [$method, $path, $body]) {
            attack($method, "{$base}/{$theirSprint}{$path}", $world['headers'], $body)->assertNotFound();
        }
    }

    expect(attackTaskState())->toBe($before);
})->group('sec', 'tenant');

it('does not let a client set the tenant, the project, the id, the status or the times of a sprint', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $other = Fx::project($world['a'], Fx::workspace($world['a'], 'OTHER'), 'OTHER', 'ACTIVE');
    $id = (string) Str::uuid();
    $sprints = "/api/v1/projects/{$project}/sprints";
    $smuggled = ['id' => $id, 'tenant_id' => $world['b'], 'project_id' => $other, 'started_at' => '2020-01-01T00:00:00Z', 'completed_at' => '2020-01-02T00:00:00Z'];
    $row = fn (string $sprint) => Fx::db()->table('sprints')->where('id', $sprint)->sole();

    $sprint = (string) attack('POST', $sprints, $world['headers'], ['name' => 'Sneaky', 'start_date' => '2027-01-04', 'end_date' => '2027-01-10'] + $smuggled)->assertCreated()->json('data.id');
    attack('PATCH', "{$sprints}/{$sprint}", $world['headers'], ['name' => 'Renamed'] + $smuggled)->assertOk();
    // The status is refused, not ignored: it has endpoints of its own.
    attack('POST', $sprints, $world['headers'], ['name' => 'Sneaky', 'start_date' => '2027-02-01', 'end_date' => '2027-02-10', 'status' => 'ACTIVE'])->assertUnprocessable();
    attack('PATCH', "{$sprints}/{$sprint}", $world['headers'], ['name' => 'Hijacked', 'status' => 'COMPLETED'])->assertUnprocessable();
    $now = $row($sprint);
    expect([$sprint !== $id, $now->tenant_id, $now->project_id, $now->name, $now->status, $now->started_at, $now->completed_at])->toBe([true, $world['a'], $project, 'Renamed', 'PLANNED', null, null]);

    // Starting and completing take their time from the clock, and no change of the sprint along with them.
    attack('POST', "{$sprints}/{$sprint}/start", $world['headers'], ['name' => 'Hijacked', 'status' => 'COMPLETED'] + $smuggled)->assertOk();
    $now = $row($sprint);
    expect([$now->tenant_id, $now->project_id, $now->name, $now->status, $now->completed_at])->toBe([$world['a'], $project, 'Renamed', 'ACTIVE', null])
        ->and($now->started_at)->not->toStartWith('2020');
    attack('POST', "{$sprints}/{$sprint}/complete", $world['headers'], ['target_sprint_id' => null, 'name' => 'Hijacked', 'status' => 'PLANNED'] + $smuggled)->assertOk();
    $now = $row($sprint);
    expect([$now->tenant_id, $now->project_id, $now->name, $now->status])->toBe([$world['a'], $project, 'Renamed', 'COMPLETED'])
        ->and($now->completed_at)->not->toStartWith('2020');
})->group('sec', 'tenant');

it('does not let someone below their role change sprints, whatever scope of task.* below TENANT they hold', function (string $who, string $scope) {
    $a = Fx::tenant();
    $climber = ScopeFixtures::person($a, null, ['task.view' => $scope, 'task.update' => $scope, 'project.view' => 'PARTICIPANT', 'project.update' => 'PARTICIPANT']);
    $headers = ['Authorization' => 'Bearer '.ScopeFixtures::token($climber), 'X-Tenant-ID' => $a];
    $tu = attackTenantUser($a, (string) $climber->id);
    $workspace = Fx::workspace($a, 'WS');
    $project = Fx::project($a, $workspace, 'TARGET', 'ACTIVE');
    if ($who === 'workspace MEMBER') {
        Fx::workspaceMember($a, $workspace, $tu, 'MEMBER');
    } elseif ($who !== 'outsider') {
        Fx::projectMember($a, $project, $tu, $who === 'project VIEWER' ? 'VIEWER' : 'MEMBER');
    }
    $running = Fx::sprint($a, $project, status: 'ACTIVE');
    $next = Fx::sprint($a, $project);
    // Even a task made by them and given to them, from the time they had a role.
    $task = Fx::task($a, $project, ['created_by' => (string) $climber->id, 'assignee_tenant_user_id' => $tu, 'sprint_id' => $running]);
    $sprints = "/api/v1/projects/{$project}/sprints";
    $before = attackTaskState();

    attack('POST', $sprints, $headers, ['name' => 'x', 'start_date' => '2028-01-01', 'end_date' => '2028-01-10'])->assertForbidden();
    attack('PATCH', "{$sprints}/{$running}", $headers, ['name' => 'x'])->assertForbidden();
    attack('DELETE', "{$sprints}/{$next}", $headers)->assertForbidden();
    attack('POST', "{$sprints}/{$next}/start", $headers)->assertForbidden();
    attack('POST', "{$sprints}/{$running}/complete", $headers, ['target_sprint_id' => null])->assertForbidden();
    // A MEMBER of the project may put tasks in a sprint, but not change the sprint.
    if ($who !== 'project MEMBER') {
        attack('PATCH', "/api/v1/tasks/{$task}", $headers, ['sprint_id' => $next])->assertForbidden();
    }
    // The numbers of a sprint are for those who see its project.
    $seen = str_starts_with($who, 'project ');
    attack('GET', "{$sprints}/{$running}/burndown", $headers)->assertStatus($seen ? 200 : 403);

    expect(attackTaskState())->toBe($before);
})->with(['project MEMBER', 'project VIEWER', 'workspace MEMBER', 'outsider'])->with(['OWN', 'PARTICIPANT'])->group('sec', 'scope');

it('treats SQL in the fields, the filters, the time zone and the address of a sprint as plain text', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $task = Fx::task($world['a'], $project);
    $sprints = "/api/v1/projects/{$project}/sprints";
    $sql = "x'); DROP TABLE sprints;--";
    $or = "' OR '1'='1";
    $days = ['start_date' => '2027-01-04', 'end_date' => '2027-01-10'];

    $sprint = attack('POST', $sprints, $world['headers'], ['name' => $sql, 'goal' => $sql] + $days)->assertCreated()->assertJsonPath('data.name', $sql)->assertJsonPath('data.goal', $sql)->json('data.id');
    $before = attackTaskState();

    attack('POST', $sprints, $world['headers'], ['name' => 'x', 'start_date' => "2027-02-01'::date--", 'end_date' => '2027-02-10'])->assertUnprocessable();
    attack('GET', "{$sprints}/".urlencode($or), $world['headers'])->assertNotFound();
    attack('POST', "{$sprints}/{$sprint}/complete", $world['headers'], ['target_sprint_id' => $or])->assertUnprocessable();
    attack('PATCH', "/api/v1/tasks/{$task}", $world['headers'], ['sprint_id' => $or])->assertUnprocessable();
    foreach (["{$sprints}?filter[status]=".urlencode($or), "{$sprints}?sort=".urlencode('start_date; DROP TABLE sprints'), "{$sprints}/{$sprint}/burndown?timezone=".urlencode("UTC'}'::timestamptz[]);--"),
        '/api/v1/tasks?filter[sprint_id]='.urlencode($or), '/api/v1/tasks?filter[sprint_id]='.urlencode("none' OR 1=1")] as $uri) {
        attack('GET', $uri, $world['headers'])->assertUnprocessable();
    }

    expect(attackTaskState())->toBe($before);
})->group('sec');

// --- Comments (task P3-06, step 6.5) ------------------------------------------------------------------------------

/** @return array<string, string> every row of the comments and their mentions, and the number of audit rows, as text */
function attackCommentState(): array
{
    return [
        'comments' => (string) Fx::db()->table('comments')->orderBy('id')->get()->toJson(),
        'mentions' => (string) Fx::db()->table('comment_mentions')->orderBy('comment_id')->orderBy('tenant_user_id')->get()->toJson(),
        'audit' => (string) Fx::db()->table('audit_logs')->count(),
    ];
}

it('does not let a forged tenant header reach a comment of another tenant, for a read or a write', function () {
    $world = attackWorld();
    $project = Fx::project($world['b'], Fx::workspace($world['b'], 'THEIRS'), 'THEIRS', 'ACTIVE');
    $task = Fx::task($world['b'], $project);
    $comment = Fx::comment($world['b'], $project, ['task_id' => $task, 'body' => ATTACK_SECRET]);
    // Even one that carries the attacker as its writer.
    $own = Fx::comment($world['b'], $project, ['body' => ATTACK_SECRET, 'created_by' => (string) $world['attacker']->id]);
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];
    $before = attackCommentState();

    foreach ([
        ['GET', "/api/v1/tasks/{$task}/comments", []],
        ['POST', "/api/v1/tasks/{$task}/comments", ['body' => 'planted']],
        ['GET', "/api/v1/projects/{$project}/comments", []],
        ['POST', "/api/v1/projects/{$project}/comments", ['body' => 'planted']],
        ['PATCH', "/api/v1/comments/{$comment}", ['body' => 'hijacked']],
        ['DELETE', "/api/v1/comments/{$comment}", []],
        ['PATCH', "/api/v1/comments/{$own}", ['body' => 'hijacked']],
        ['DELETE', "/api/v1/comments/{$own}", []],
    ] as [$method, $uri, $body]) {
        $response = attack($method, $uri, $forged, $body)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
        expect((string) json_encode($response->json()))->not->toContain(ATTACK_SECRET);
    }

    expect(attackCommentState())->toBe($before);
})->group('sec', 'tenant');

it('does not find a task, a project or a comment of another tenant, nor answer to one or name a person of it', function () {
    $world = attackWorld();
    $mine = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $myTask = Fx::task($world['a'], $mine);
    $theirs = Fx::project($world['b'], Fx::workspace($world['b'], 'THEIRS'), 'THEIRS', 'ACTIVE');
    $theirTask = Fx::task($world['b'], $theirs);
    $theirComment = Fx::comment($world['b'], $theirs, ['task_id' => $theirTask, 'body' => ATTACK_SECRET, 'created_by' => (string) $world['attacker']->id]);
    Fx::comment($world['b'], $theirs, ['task_id' => $theirTask, 'parent_comment_id' => $theirComment, 'body' => ATTACK_SECRET]);
    $theirMember = (string) $world['bMember']->id;
    Fx::projectMember($world['b'], $theirs, attackTenantUser($world['b'], $theirMember), 'MEMBER');
    Fx::db()->table('users')->where('id', $theirMember)->update(['full_name' => ATTACK_SECRET]);
    // A text that names them got in some other way: it still says no name.
    Fx::comment($world['a'], $mine, ['task_id' => $myTask, 'body' => "@{{$theirMember}}"]);
    $before = attackCommentState();

    foreach (["tasks/{$theirTask}", "projects/{$theirs}"] as $on) {
        attack('GET', "/api/v1/{$on}/comments", $world['headers'])->assertNotFound();
        attack('POST', "/api/v1/{$on}/comments", $world['headers'], ['body' => 'planted'])->assertNotFound();
    }
    attack('PATCH', "/api/v1/comments/{$theirComment}", $world['headers'], ['body' => 'hijacked'])->assertNotFound();
    attack('DELETE', "/api/v1/comments/{$theirComment}", $world['headers'])->assertNotFound();

    $comments = "/api/v1/tasks/{$myTask}/comments";
    attack('GET', "{$comments}?filter[parent_id]={$theirComment}", $world['headers'])->assertOk()->assertJsonPath('meta.total', 0);
    attack('POST', $comments, $world['headers'], ['body' => 'x', 'parent_id' => $theirComment])->assertUnprocessable()->assertJsonPath('error.code', 'comment_parent_invalid');
    // The answer is that for a person who does not exist, but for the id.
    $refused = array_map(fn (string $id) => str_replace($id, '?', (string) json_encode(attack('POST', $comments, $world['headers'], ['body' => "@{{$id}}"])->assertUnprocessable()->json('error'))), [$theirMember, (string) Str::uuid()]);
    expect($refused[0])->toBe($refused[1])->toContain('comment_mention_invalid');
    $list = attack('GET', $comments, $world['headers'])->assertOk()->assertJsonPath('data.0.mentions', []);
    expect((string) $list->getContent())->not->toContain(ATTACK_SECRET)
        ->and(attackCommentState())->toBe($before);
})->group('sec', 'tenant');

it('does not let a client set the tenant, the place, the writer, the times or the HTML of a comment', function () {
    $world = attackWorld();
    $workspace = Fx::workspace($world['a'], 'MINE');
    $project = Fx::project($world['a'], $workspace, 'MINE', 'ACTIVE');
    $other = Fx::project($world['a'], $workspace, 'OTHER', 'ACTIVE');
    $task = Fx::task($world['a'], $project);
    $member = (string) $world['aMember']->id;
    Fx::projectMember($world['a'], $project, attackTenantUser($world['a'], $member), 'MEMBER');
    $id = (string) Str::uuid();
    $smuggled = [
        'id' => $id, 'tenant_id' => $world['b'], 'project_id' => $other, 'task_id' => Fx::task($world['a'], $other), 'created_by' => $member, 'author' => ['id' => $member],
        'created_at' => '2020-01-01T00:00:00Z', 'edited_at' => '2020-01-01T00:00:00Z', 'deleted_at' => '2020-01-01T00:00:00Z', 'body_html' => '<script>1</script>', 'mentions' => [['id' => $member]],
    ];

    $made = attack('POST', "/api/v1/tasks/{$task}/comments", $world['headers'], ['body' => 'mine'] + $smuggled)->assertCreated();
    $comment = (string) $made->json('data.id');
    $row = fn () => (array) Fx::db()->table('comments')->where('id', $comment)->sole();
    $kept = ['tenant_id' => $world['a'], 'project_id' => $project, 'task_id' => $task, 'parent_comment_id' => null, 'created_by' => (string) $world['attacker']->id, 'deleted_at' => null];
    $first = $row();
    expect($comment)->not->toBe($id)
        ->and(array_intersect_key($first, $kept))->toEqual($kept)
        ->and($first['edited_at'])->toBeNull()
        ->and((string) $first['created_at'])->not->toStartWith('2020')
        ->and($made->json('data.body_html'))->toBe("<p>mine</p>\n")
        ->and($made->json('data.mentions'))->toBe([]);

    // A change takes the text only. A parent is refused, not ignored.
    $parent = Fx::comment($world['a'], $project, ['task_id' => $task]);
    attack('PATCH', "/api/v1/comments/{$comment}", $world['headers'], ['body' => 'hijacked', 'parent_id' => $parent])->assertUnprocessable();
    attack('PATCH', "/api/v1/comments/{$comment}", $world['headers'], ['body' => 'changed', 'parent_comment_id' => $parent] + $smuggled)->assertOk();
    $now = $row();
    expect(array_intersect_key($now, $kept))->toEqual($kept)
        ->and([$now['body'], $now['created_at']])->toBe(['changed', $first['created_at']])
        ->and((string) $now['edited_at'])->not->toStartWith('2020')
        ->and(Fx::db()->table('comment_mentions')->count())->toBe(0);
})->group('sec', 'tenant');

it('does not let someone below their role write, change or delete comments, whatever scope of task.* below TENANT they hold', function (string $who, string $scope) {
    $a = Fx::tenant();
    $climber = ScopeFixtures::person($a, null, ['task.view' => $scope, 'task.update' => $scope, 'project.view' => 'PARTICIPANT', 'project.update' => 'PARTICIPANT', 'comment.create' => 'TENANT']);
    $headers = ['Authorization' => 'Bearer '.ScopeFixtures::token($climber), 'X-Tenant-ID' => $a];
    $tu = attackTenantUser($a, (string) $climber->id);
    $workspace = Fx::workspace($a, 'WS');
    $project = Fx::project($a, $workspace, 'TARGET', 'ACTIVE');
    if ($who === 'workspace MEMBER') {
        Fx::workspaceMember($a, $workspace, $tu, 'MEMBER');
    } elseif ($who !== 'outsider') {
        Fx::projectMember($a, $project, $tu, $who === 'project VIEWER' ? 'VIEWER' : 'MEMBER');
    }
    // A task made by them and given to them, and a comment of theirs, from the time they had a role.
    $task = Fx::task($a, $project, ['created_by' => (string) $climber->id, 'assignee_tenant_user_id' => $tu]);
    $places = ["tasks/{$task}" => ['task_id' => $task], "projects/{$project}" => []];
    $cases = [];
    foreach ($places as $on => $columns) {
        $cases[$on] = [Fx::comment($a, $project, $columns), Fx::comment($a, $project, $columns + ['created_by' => (string) $climber->id])];
    }
    $before = attackCommentState();
    $member = $who === 'project MEMBER';

    foreach ($cases as $on => [$others, $own]) {
        attack('GET', "/api/v1/{$on}/comments", $headers)->assertStatus(str_starts_with($who, 'project ') ? 200 : 403);
        attack('PATCH', "/api/v1/comments/{$others}", $headers, ['body' => 'x'])->assertForbidden();
        attack('DELETE', "/api/v1/comments/{$others}", $headers)->assertForbidden();
        if (! $member) {
            attack('POST', "/api/v1/{$on}/comments", $headers, ['body' => 'x'])->assertForbidden();
            attack('POST', "/api/v1/{$on}/comments", $headers, ['body' => 'x', 'parent_id' => $own])->assertForbidden();
            attack('PATCH', "/api/v1/comments/{$own}", $headers, ['body' => 'x'])->assertForbidden();
            attack('DELETE', "/api/v1/comments/{$own}", $headers)->assertForbidden();
        }
    }

    expect(attackCommentState())->toBe($before);
})->with(['project MEMBER', 'project VIEWER', 'workspace MEMBER', 'outsider'])->with(['OWN', 'PARTICIPANT'])->group('sec', 'scope');

it('treats SQL in the text, the filters and the address of a comment as plain text', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $task = Fx::task($world['a'], $project);
    $comments = "/api/v1/tasks/{$task}/comments";
    $sql = "x'); DROP TABLE comments;--";
    $or = "' OR '1'='1";

    $id = attack('POST', $comments, $world['headers'], ['body' => $sql])->assertCreated()->assertJsonPath('data.body', $sql)->json('data.id');
    // A mark that is no id is text, not a person.
    attack('PATCH', "/api/v1/comments/{$id}", $world['headers'], ['body' => "@{{$or}}"])->assertOk()->assertJsonPath('data.mentions', []);
    $before = attackCommentState();

    attack('POST', $comments, $world['headers'], ['body' => 'x', 'parent_id' => $or])->assertUnprocessable();
    foreach (["{$comments}?filter[parent_id]=".urlencode($or), "{$comments}?sort=".urlencode('created_at; DROP TABLE comments'), "{$comments}?filter[created_by]=".urlencode($or), "{$comments}?per_page=".urlencode('1; DROP TABLE comments')] as $uri) {
        attack('GET', $uri, $world['headers'])->assertUnprocessable();
    }
    foreach ([['GET', '/api/v1/tasks/'.urlencode($or).'/comments'], ['GET', '/api/v1/projects/'.urlencode($or).'/comments'], ['PATCH', '/api/v1/comments/'.urlencode($or)], ['DELETE', '/api/v1/comments/'.urlencode($or)]] as [$method, $uri]) {
        attack($method, $uri, $world['headers'], $method === 'PATCH' ? ['body' => 'x'] : [])->assertNotFound();
    }

    expect(attackCommentState())->toBe($before);
})->group('sec');

it('does not let the name of a person run anything in the comment that mentions them', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $member = (string) $world['aMember']->id;
    Fx::projectMember($world['a'], $project, attackTenantUser($world['a'], $member), 'MEMBER');
    $name = '"><img src=x onerror=alert(1)></bdi><script>alert(2)</script>';
    Fx::db()->table('users')->where('id', $member)->update(['full_name' => $name]);

    $html = (string) attack('POST', "/api/v1/projects/{$project}/comments", $world['headers'], ['body' => "[@{{$member}}](https://a.test/@{{$member}}) **@{{$member}}**"])
        ->assertCreated()->assertJsonPath('data.mentions.0.full_name', $name)->json('data.body_html');

    preg_match_all('/<\/?([a-z]+)/', $html, $tags);
    expect(array_values(array_unique($tags[1])))->toBe(['p', 'a', 'bdi', 'strong'])
        ->and(substr_count($html, htmlspecialchars($name, ENT_QUOTES | ENT_HTML5)))->toBe(2);
})->group('sec');

// --- Activities (task P3-07, step 7.4) ----------------------------------------------------------------------------

it('does not show the activities of another tenant, by a forged header, by its ids or by a cursor of its list', function () {
    $world = attackWorld();
    $mine = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $myRow = Fx::activity($world['a'], $mine, ['occurred_at' => '2026-12-01 00:00:00+00']);
    $theirs = Fx::project($world['b'], Fx::workspace($world['b'], 'THEIRS'), 'THEIRS', 'ACTIVE');
    $theirTask = Fx::task($world['b'], $theirs, ['title' => ATTACK_SECRET]);
    $values = ['task_id' => $theirTask, 'subject_type' => 'task', 'subject_id' => $theirTask, 'action' => 'task.updated', 'new_values' => json_encode(['title' => ATTACK_SECRET])];
    Fx::activity($world['b'], $theirs, $values + ['occurred_at' => '2026-12-02 00:00:00+00']);
    $theirRow = Fx::activity($world['b'], $theirs, $values + ['occurred_at' => '2026-12-03 00:00:00+00']);
    $forged = ['Authorization' => $world['headers']['Authorization'], 'X-Tenant-ID' => $world['b']];

    foreach (["tasks/{$theirTask}", "projects/{$theirs}"] as $on) {
        $response = attack('GET', "/api/v1/{$on}/activities", $forged)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
        expect((string) $response->getContent())->not->toContain(ATTACK_SECRET);
        attack('GET', "/api/v1/{$on}/activities", $world['headers'])->assertNotFound();
    }

    // A cursor says where to read on, never whose rows: one made from the other list only cuts the own one.
    $cursor = rtrim(strtr(base64_encode("2026-12-03 00:00:00.000000+00:00|{$theirRow}"), '+/', '-_'), '=');
    $list = attack('GET', "/api/v1/projects/{$mine}/activities?cursor={$cursor}", $world['headers'])->assertOk();
    expect($list->json('data.*.id'))->toBe([$myRow])
        ->and((string) $list->getContent())->not->toContain(ATTACK_SECRET);
})->group('sec', 'tenant');

it('gives nobody a way to add, change or remove an activity, nor to say who did what and when', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    $task = Fx::task($world['a'], $project);
    $row = Fx::activity($world['a'], $project, ['task_id' => $task]);
    $state = fn (): string => (string) Fx::db()->table('activities')->orderBy('id')->get()->toJson();
    $before = $state();

    foreach (["tasks/{$task}/activities", "projects/{$project}/activities", "tasks/{$task}/activities/{$row}", "activities/{$row}"] as $uri) {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            expect(attack($method, "/api/v1/{$uri}", $world['headers'], ['action' => 'task.deleted'])->getStatusCode())->toBeIn([404, 405]);
        }
    }
    expect($state())->toBe($before);

    attack('PATCH', "/api/v1/tasks/{$task}", $world['headers'], [
        'title' => 'Renamed', 'actor_id' => (string) $world['aMember']->id, 'occurred_at' => '2020-01-01T00:00:00Z', 'action' => 'task.deleted',
        'old' => ['title' => 'x'], 'old_values' => ['title' => 'x'], 'activity' => ['id' => $row],
    ])->assertOk();

    $written = Fx::db()->table('activities')->where('id', '!=', $row)->sole();
    expect([$written->action, $written->actor_id])->toBe(['task.updated', (string) $world['attacker']->id])
        ->and((string) $written->occurred_at)->not->toStartWith('2020')
        ->and((string) $written->old_values)->not->toContain('"x"');
})->group('sec', 'tenant');

it('does not give away a task out of the reach of task.view, whichever way the project timeline is read', function (string $who) {
    $a = Fx::tenant();
    $grants = ['project.view' => 'PARTICIPANT'] + ($who === 'OWN' ? ['task.view' => 'OWN'] : []);
    $climber = ScopeFixtures::person($a, null, $grants);
    $headers = ['Authorization' => 'Bearer '.ScopeFixtures::token($climber), 'X-Tenant-ID' => $a];
    $project = Fx::project($a, Fx::workspace($a, 'WS'), 'TARGET', 'ACTIVE');
    Fx::projectMember($a, $project, attackTenantUser($a, (string) $climber->id), 'MEMBER');
    $hidden = Fx::task($a, $project, ['title' => ATTACK_SECRET]);
    $own = Fx::task($a, $project, ['created_by' => (string) $climber->id]);
    // Another project of the tenant, which row-level security does not keep apart: none of its rows belong here.
    $other = Fx::project($a, Fx::workspace($a, 'WS2'), 'OTHER', 'ACTIVE');
    foreach (['project', 'task', 'comment'] as $subject) {
        Fx::activity($a, $other, ['subject_type' => $subject, 'new_values' => json_encode(['name' => ATTACK_SECRET])]);
    }
    foreach (range(1, 4) as $i) {
        Fx::activity($a, $project, ['task_id' => $hidden, 'subject_type' => 'task', 'subject_id' => $hidden, 'action' => 'task.updated', 'new_values' => json_encode(['title' => ATTACK_SECRET])]);
        Fx::activity($a, $project, ['task_id' => $hidden, 'subject_type' => 'comment', 'subject_id' => (string) Str::uuid(), 'action' => 'comment.created']);
        Fx::activity($a, $project, ['task_id' => $own, 'subject_type' => 'task', 'subject_id' => $own, 'action' => 'task.updated']);
    }
    $uri = "/api/v1/projects/{$project}/activities";

    foreach (['', '&filter[subject]=task', '&filter[subject]=comment'] as $filter) {
        $cursor = '';
        $seen = [];
        do {
            $page = attack('GET', "{$uri}?per_page=1{$filter}{$cursor}", $headers)->assertOk();
            expect((string) $page->getContent())->not->toContain(ATTACK_SECRET)
                ->and((string) $page->getContent())->not->toContain($hidden);
            $seen = [...$seen, ...(array) $page->json('data')];
            $next = $page->json('meta.next_cursor');
            $cursor = $next === null ? '' : "&cursor={$next}";
        } while ($next !== null);
        expect($seen)->toHaveCount($who === 'OWN' && $filter !== '&filter[subject]=comment' ? 4 : 0, $filter);
    }
    attack('GET', "/api/v1/tasks/{$hidden}/activities", $headers)->assertForbidden();
})->with(['OWN', 'no task.view'])->group('sec', 'scope');

it('treats SQL in the cursor, the filters and the address of a timeline as plain text', function () {
    $world = attackWorld();
    $project = Fx::project($world['a'], Fx::workspace($world['a'], 'MINE'), 'MINE', 'ACTIVE');
    Fx::activity($world['a'], $project);
    $uri = "/api/v1/projects/{$project}/activities";
    $or = "' OR '1'='1";
    $packed = fn (string $text): string => rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    $row = '0198a1c2-0000-7000-8000-0000000000ff';

    foreach ([
        'cursor='.urlencode($or),
        'cursor='.$packed("2026-12-01 00:00:00.000000+00:00|{$or}"),
        'cursor='.$packed("{$or}|{$row}"),
        'cursor='.$packed("2026-12-01 00:00:00.000000+00:00'; DROP TABLE activities;--|{$row}"),
        'filter[subject]='.urlencode($or),
        'filter[actor_id]='.urlencode($or),
        'sort='.urlencode('occurred_at; DROP TABLE activities'),
        'per_page='.urlencode('1; DROP TABLE activities'),
    ] as $query) {
        attack('GET', "{$uri}?{$query}", $world['headers'])->assertUnprocessable();
    }
    foreach (['tasks', 'projects'] as $kind) {
        attack('GET', "/api/v1/{$kind}/".urlencode($or).'/activities', $world['headers'])->assertNotFound();
    }

    expect(Fx::db()->table('activities')->count())->toBe(1);
})->group('sec');

// --- Attached files (P3-08) ------------------------------------------------------------------------------------

it('takes nothing about an attached file from the request but the file', function () {
    Storage::fake(config('filesystems.default'));
    $tenant = Fx::tenant();
    $user = ScopeFixtures::person($tenant, null, ['task.view' => 'TENANT', 'attachment.create' => 'TENANT']);
    $project = Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE');
    $task = Fx::task($tenant, $project);
    $forged = [
        'tenant_id' => Fx::tenant(), 'project_id' => (string) Str::uuid(), 'task_id' => (string) Str::uuid(), 'comment_id' => (string) Str::uuid(),
        'created_by' => (string) Str::uuid(), 'storage_path' => '../../secrets', 'mime_type' => 'text/html', 'size_bytes' => 1, 'original_name' => 'evil.html',
    ];

    Http::upload("/api/v1/tasks/{$task}/attachments", ['Authorization' => 'Bearer '.ScopeFixtures::token($user), 'X-Tenant-ID' => $tenant], $forged, 'hello', 'a.txt')->assertCreated();

    $row = Fx::db()->table('attachments')->sole();
    expect([$row->tenant_id, $row->project_id, $row->task_id, $row->comment_id, $row->created_by, $row->mime_type, $row->size_bytes, $row->original_name])
        ->toBe([$tenant, $project, $task, null, (string) $user->id, 'text/plain', 5, 'a.txt'])
        ->and($row->storage_path)->toStartWith('attachments/');
})->group('sec');

it('lets no token of an integration attach, link or delete a file', function () {
    Storage::fake(config('filesystems.default'));
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE');
    $file = Fx::attachment($tenant, $project);
    $id = Fx::integrationToken($tenant, 'bot', null, 'secret-files');
    $headers = ['Authorization' => 'Bearer '.$id.'|secret-files', 'X-Tenant-ID' => $tenant];

    foreach ([['GET', "attachments/{$file}/link"], ['DELETE', "attachments/{$file}"], ['GET', "projects/{$project}/attachments"]] as [$method, $uri]) {
        Http::send($method, "/api/v1/{$uri}", $headers)->assertForbidden();
    }
    Http::upload("/api/v1/projects/{$project}/attachments", $headers, [], 'hello', 'a.txt')->assertForbidden();
    expect(Storage::disk()->allFiles())->toBe([])->and(Fx::db()->table('attachments')->whereNull('deleted_at')->count())->toBe(1);
})->group('sec');
