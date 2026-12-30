<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-01, step 1.3: /project-workspaces and the people in them. Every case runs through the HTTP API, as a person with
// a phone token, so the middleware, the request validation, the scope and the role in the workspace all count.

const PW_URI = '/api/v1/project-workspaces';

const PW_MISSING = '0198a1c2-0000-7000-8000-0000000000ff';

/** Admin of the tenant: create and every data permission at TENANT. */
const PW_ADMIN = [
    'project_workspace.create' => 'TENANT', 'project_workspace.view' => 'TENANT', 'project_workspace.update' => 'TENANT',
    'project_workspace.delete' => 'TENANT', 'project_workspace.manage_members' => 'TENANT',
];

/** Member of the tenant: the four data permissions at PARTICIPANT, no create. */
const PW_PARTICIPANT = [
    'project_workspace.view' => 'PARTICIPANT', 'project_workspace.update' => 'PARTICIPANT',
    'project_workspace.delete' => 'PARTICIPANT', 'project_workspace.manage_members' => 'PARTICIPANT',
];

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function pwCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * A person of the tenant (no employee), their tenant_users id and a phone token.
 *
 * @param  array<string, string>  $grants
 * @return array{user: string, tu: string, token: string}
 */
function pwPerson(string $tenant, array $grants): array
{
    $user = ScopeFixtures::person($tenant, null, $grants);

    return ['user' => (string) $user->id, 'tu' => pwTenantUser($tenant, (string) $user->id), 'token' => ScopeFixtures::token($user)];
}

function pwTenantUser(string $tenant, string $userId): string
{
    return (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $userId)->whereNull('deleted_at')->value('id');
}

/**
 * Someone of the tenant who holds nothing and never signs in here: a person to put in workspaces.
 *
 * @return array{user: string, tu: string}
 */
function pwBystander(string $tenant, string $status = 'ACTIVE'): array
{
    $user = (string) User::factory()->create()->id;

    return ['user' => $user, 'tu' => Fx::membership($tenant, $user, $status)];
}

/** @return list<string> the actions of the audit entries about a workspace, oldest first */
function pwAuditActions(string $workspace): array
{
    return array_values(array_map('strval', Fx::db()->table('audit_logs')->where('resource_type', 'project_workspace')->where('resource_id', $workspace)->orderBy('created_at')->pluck('action')->all()));
}

function pwRole(string $tenant, string $workspace, string $tenantUser): ?string
{
    $role = Fx::db()->table('workspace_members')->where('tenant_id', $tenant)->where('workspace_id', $workspace)->where('tenant_user_id', $tenantUser)->value('role');

    return $role === null ? null : (string) $role;
}

// --- Create ----------------------------------------------------------------------------------------------------

it('creates a workspace, makes the creator its first owner, and writes an audit entry', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);

    $response = pwCall($admin['token'], $tenant, 'POST', PW_URI, ['code' => 'MOBILE', 'name' => 'Mobile apps', 'description' => 'iOS and Android'])->assertCreated();
    $id = (string) $response->json('data.id');

    expect(array_keys($response->json('data')))->toBe(['id', 'code', 'name', 'description', 'created_by', 'created_at', 'updated_at', 'abilities'])
        ->and($response->json('data.created_by'))->toBe($admin['user'])
        ->and(Fx::db()->table('workspaces')->where('id', $id)->where('tenant_id', $tenant)->exists())->toBeTrue()
        ->and(pwRole($tenant, $id, $admin['tu']))->toBe('OWNER');

    $audit = Fx::db()->table('audit_logs')->where('action', 'project_workspace.created')->firstOrFail();
    expect($audit->resource_id)->toBe($id)
        ->and(json_decode($audit->new_values, true))->toEqual(['code' => 'MOBILE', 'name' => 'Mobile apps', 'description' => 'iOS and Android', 'owner_user_id' => $admin['user']]);
})->group('auth', 'tenant');

it('refuses create without project_workspace.create, as the Member role has it', function () {
    $tenant = Fx::tenant();
    $member = pwPerson($tenant, PW_PARTICIPANT);

    pwCall($member['token'], $tenant, 'POST', PW_URI, ['code' => 'X', 'name' => 'X'])->assertForbidden();
    expect(Fx::db()->table('workspaces')->count())->toBe(0);
})->group('auth', 'rbac');

it('answers 409 workspace_code_taken for a live code of the tenant, whatever the letter case, and frees it on delete', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $old = Fx::workspace($tenant, 'mobile');
    $create = fn () => pwCall($admin['token'], $tenant, 'POST', PW_URI, ['code' => 'MOBILE', 'name' => 'Mobile']);

    $create()->assertStatus(409)->assertJsonPath('error.code', 'workspace_code_taken');

    Fx::db()->table('workspaces')->where('id', $old)->update(['deleted_at' => now()]);
    $create()->assertCreated();
})->group('auth', 'tenant');

it('allows the same code in another tenant', function () {
    $other = Fx::tenant();
    Fx::workspace($other, 'MOBILE');
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);

    pwCall($admin['token'], $tenant, 'POST', PW_URI, ['code' => 'MOBILE', 'name' => 'Mobile'])->assertCreated();
})->group('auth', 'tenant');

it('refuses bad input with validation_failed, creating nothing', function (array $body, string $field) {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);

    pwCall($admin['token'], $tenant, 'POST', PW_URI, $body)
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => [$field]]]]);
    expect(Fx::db()->table('workspaces')->count())->toBe(0);
})->with([
    'no code' => [['name' => 'X'], 'code'],
    'lower-case code' => [['code' => 'mobile', 'name' => 'X'], 'code'],
    'code too long' => [['code' => str_repeat('A', 51), 'name' => 'X'], 'code'],
    'no name' => [['code' => 'X'], 'name'],
    'control character in name' => [['code' => 'X', 'name' => "a\x07b"], 'name'],
    'description too long' => [['code' => 'X', 'name' => 'X', 'description' => str_repeat('a', 5001)], 'description'],
    'NUL in the description' => [['code' => 'X', 'name' => 'X', 'description' => "a\0b"], 'description'],
])->group('auth');

it('refuses a NUL in the description on a change too, which the database could not hold', function () {
    $tenant = Fx::tenant();

    pwCall(pwPerson($tenant, PW_ADMIN)['token'], $tenant, 'PATCH', PW_URI.'/'.Fx::workspace($tenant), ['description' => "a\0b"])
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => ['description']]]]);
})->group('auth');

// --- List and show ----------------------------------------------------------------------------------------------

it('lists every workspace for TENANT scope and only the ones the caller is an active member of for PARTICIPANT', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $member = pwPerson($tenant, PW_PARTICIPANT);
    $mine = Fx::workspace($tenant, 'MINE');
    $other = Fx::workspace($tenant, 'OTHER');
    $gone = Fx::workspace($tenant, 'GONE');
    Fx::workspaceMember($tenant, $mine, $member['tu'], 'VIEWER');
    Fx::workspaceMember($tenant, $gone, $member['tu'], 'OWNER');
    Fx::db()->table('workspaces')->where('id', $gone)->update(['deleted_at' => now()]);
    Fx::workspace(Fx::tenant(), 'FOREIGN');

    $codes = fn (array $person) => array_column((array) pwCall($person['token'], $tenant, 'GET', PW_URI.'?sort=code')->assertOk()->json('data'), 'code');

    expect($codes($admin))->toBe(['MINE', 'OTHER'])
        ->and($codes($member))->toBe(['MINE']);
    expect($other)->not->toBe($mine);
})->group('auth', 'scope', 'tenant');

it('shows a workspace in scope, 403 outside it, 404 for one that is missing, deleted or of another tenant', function () {
    $tenant = Fx::tenant();
    $member = pwPerson($tenant, PW_PARTICIPANT);
    $mine = Fx::workspace($tenant, 'MINE');
    $other = Fx::workspace($tenant, 'OTHER');
    $gone = Fx::workspace($tenant, 'GONE');
    Fx::workspaceMember($tenant, $mine, $member['tu'], 'VIEWER');
    Fx::db()->table('workspaces')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::workspace(Fx::tenant(), 'FOREIGN');

    pwCall($member['token'], $tenant, 'GET', PW_URI.'/'.$mine)->assertOk()->assertJsonPath('data.code', 'MINE');
    pwCall($member['token'], $tenant, 'GET', PW_URI.'/'.$other)->assertForbidden();
    foreach ([PW_MISSING, $gone, $foreign] as $id) {
        pwCall($member['token'], $tenant, 'GET', PW_URI.'/'.$id)->assertNotFound();
    }
})->group('auth', 'scope', 'tenant');

it('reaches nothing with PARTICIPANT once the tenant membership is suspended', function () {
    $tenant = Fx::tenant();
    $member = pwPerson($tenant, PW_PARTICIPANT);
    $admin = pwPerson($tenant, PW_ADMIN);
    $mine = Fx::workspace($tenant, 'MINE');
    Fx::workspaceMember($tenant, $mine, $member['tu'], 'OWNER');
    Fx::workspaceMember($tenant, $mine, $admin['tu'], 'OWNER');

    pwCall($member['token'], $tenant, 'GET', PW_URI)->assertOk()->assertJsonCount(1, 'data');

    Fx::db()->table('tenant_users')->where('id', $member['tu'])->update(['status' => 'SUSPENDED']);
    // The tenant middleware turns a suspended person away before any scope is asked.
    pwCall($member['token'], $tenant, 'GET', PW_URI)->assertForbidden();
    // The member row stays, and the list of an admin shows its status.
    pwCall($admin['token'], $tenant, 'GET', PW_URI."/{$mine}/members?sort=role")->assertOk()
        ->assertJsonFragment(['user_id' => $member['user'], 'status' => 'SUSPENDED', 'role' => 'OWNER']);
})->group('auth', 'scope');

// --- Update -----------------------------------------------------------------------------------------------------

it('changes the fields sent, with the old and new values in the audit entry, and writes nothing when nothing differs', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    Fx::db()->table('workspaces')->where('id', $ws)->update(['description' => 'Old']);

    pwCall($admin['token'], $tenant, 'PATCH', PW_URI.'/'.$ws, ['name' => 'Apps', 'description' => null])->assertOk()
        ->assertJsonPath('data.name', 'Apps')->assertJsonPath('data.description', null)->assertJsonPath('data.code', 'MOBILE');

    $audit = Fx::db()->table('audit_logs')->where('action', 'project_workspace.updated')->firstOrFail();
    expect(json_decode($audit->old_values, true))->toEqual(['name' => 'Workspace MOBILE', 'description' => 'Old'])
        ->and(json_decode($audit->new_values, true))->toEqual(['name' => 'Apps', 'description' => null]);

    pwCall($admin['token'], $tenant, 'PATCH', PW_URI.'/'.$ws, ['name' => 'Apps'])->assertOk();
    expect(pwAuditActions($ws))->toBe(['project_workspace.updated']);
})->group('auth');

it('answers 409 for a code another live workspace holds, and 422 for an empty body', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    Fx::workspace($tenant, 'WEB');

    pwCall($admin['token'], $tenant, 'PATCH', PW_URI.'/'.$ws, ['code' => 'WEB'])->assertStatus(409)->assertJsonPath('error.code', 'workspace_code_taken');
    pwCall($admin['token'], $tenant, 'PATCH', PW_URI.'/'.$ws, [])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    pwCall($admin['token'], $tenant, 'PATCH', PW_URI.'/'.$ws, ['code' => 'MOBILE-2'])->assertOk()->assertJsonPath('data.code', 'MOBILE-2');
})->group('auth');

it('lets only an OWNER change, delete or manage the members of a workspace with PARTICIPANT scope', function (?string $role, int $status) {
    $tenant = Fx::tenant();
    $caller = pwPerson($tenant, PW_PARTICIPANT);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $owner = pwBystander($tenant);
    Fx::workspaceMember($tenant, $ws, $owner['tu'], 'OWNER');
    if ($role !== null) {
        Fx::workspaceMember($tenant, $ws, $caller['tu'], $role);
    }
    $other = pwBystander($tenant);

    pwCall($caller['token'], $tenant, 'PATCH', PW_URI.'/'.$ws, ['name' => 'New'])->assertStatus($status);
    pwCall($caller['token'], $tenant, 'POST', PW_URI."/{$ws}/members", ['user_id' => $other['user'], 'role' => 'MEMBER'])->assertStatus($status === 200 ? 201 : $status);
    pwCall($caller['token'], $tenant, 'PATCH', PW_URI."/{$ws}/members/{$other['user']}", ['role' => 'VIEWER'])->assertStatus($status === 200 ? 200 : $status);
    pwCall($caller['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/{$other['user']}")->assertStatus($status === 200 ? 204 : $status);
    pwCall($caller['token'], $tenant, 'DELETE', PW_URI.'/'.$ws)->assertStatus($status === 200 ? 204 : $status);
    // Looking needs any role.
    expect(pwCall($caller['token'], $tenant, 'GET', PW_URI."/{$ws}/members")->status())->toBe(match (true) {
        $role === null => 403,
        $status === 200 => 404, // deleted just above
        default => 200,
    });
})->with([
    'OWNER' => ['OWNER', 200],
    'MEMBER' => ['MEMBER', 403],
    'VIEWER' => ['VIEWER', 403],
    'not in it' => [null, 403],
])->group('auth', 'scope', 'rbac');

it('lets TENANT scope change a workspace it is not a member of', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $person = pwBystander($tenant);

    pwCall($admin['token'], $tenant, 'PATCH', PW_URI.'/'.$ws, ['name' => 'New'])->assertOk();
    pwCall($admin['token'], $tenant, 'POST', PW_URI."/{$ws}/members", ['user_id' => $person['user'], 'role' => 'OWNER'])->assertCreated();
    expect(pwRole($tenant, $ws, $admin['tu']))->toBeNull();
})->group('auth', 'scope');

// --- Delete -----------------------------------------------------------------------------------------------------

it('soft-deletes a workspace with an audit entry, and its members lose it on their next request', function () {
    $tenant = Fx::tenant();
    $member = pwPerson($tenant, PW_PARTICIPANT);
    $ws = Fx::workspace($tenant, 'MOBILE');
    Fx::workspaceMember($tenant, $ws, $member['tu'], 'OWNER');

    pwCall($member['token'], $tenant, 'GET', PW_URI)->assertJsonCount(1, 'data');
    pwCall($member['token'], $tenant, 'DELETE', PW_URI.'/'.$ws)->assertNoContent();

    expect(Fx::db()->table('workspaces')->where('id', $ws)->value('deleted_at'))->not->toBeNull()
        ->and(pwRole($tenant, $ws, $member['tu']))->toBe('OWNER') // the rows stay
        ->and(pwAuditActions($ws))->toBe(['project_workspace.deleted']);
    pwCall($member['token'], $tenant, 'GET', PW_URI)->assertJsonCount(0, 'data');
})->group('auth', 'scope');

// --- Members ----------------------------------------------------------------------------------------------------

it('lists the members with role and status, and leaves out someone who left the tenant', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $active = pwBystander($tenant);
    $suspended = pwBystander($tenant, 'SUSPENDED');
    $left = pwBystander($tenant);
    Fx::workspaceMember($tenant, $ws, $active['tu'], 'OWNER');
    Fx::workspaceMember($tenant, $ws, $suspended['tu'], 'MEMBER');
    Fx::workspaceMember($tenant, $ws, $left['tu'], 'VIEWER');
    Fx::db()->table('tenant_users')->where('id', $left['tu'])->update(['deleted_at' => now()]);

    $data = pwCall($admin['token'], $tenant, 'GET', PW_URI."/{$ws}/members?sort=role")->assertOk()->json('data');

    expect(array_keys($data[0]))->toBe(['workspace_id', 'user_id', 'full_name', 'role', 'status', 'created_at'])
        ->and(array_map(fn ($m) => [$m['user_id'], $m['role'], $m['status']], $data))->toBe([
            [$suspended['user'], 'MEMBER', 'SUSPENDED'],
            [$active['user'], 'OWNER', 'ACTIVE'],
        ]);
})->group('auth');

it('puts an ACTIVE member of the tenant in a workspace, with an audit entry, and gives them its scope at once', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $member = pwPerson($tenant, PW_PARTICIPANT);
    $ws = Fx::workspace($tenant, 'MOBILE');

    pwCall($member['token'], $tenant, 'GET', PW_URI.'/'.$ws)->assertForbidden();
    pwCall($admin['token'], $tenant, 'POST', PW_URI."/{$ws}/members", ['user_id' => $member['user'], 'role' => 'VIEWER'])->assertCreated()
        ->assertJson(['data' => ['workspace_id' => $ws, 'user_id' => $member['user'], 'role' => 'VIEWER', 'status' => 'ACTIVE']]);

    $audit = Fx::db()->table('audit_logs')->where('action', 'project_workspace.member_added')->firstOrFail();
    expect(json_decode($audit->new_values, true))->toEqual(['user_id' => $member['user'], 'role' => 'VIEWER']);
    pwCall($member['token'], $tenant, 'GET', PW_URI.'/'.$ws)->assertOk();
})->group('auth', 'scope');

it('answers 422 workspace_member_not_found for someone who is not an ACTIVE member of the tenant', function (string $case) {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $user = match ($case) {
        'unknown' => PW_MISSING,
        'of another tenant' => pwBystander(Fx::tenant())['user'],
        'left the tenant' => (function () use ($tenant) {
            $p = pwBystander($tenant);
            Fx::db()->table('tenant_users')->where('id', $p['tu'])->update(['deleted_at' => now()]);

            return $p['user'];
        })(),
        default => pwBystander($tenant, $case)['user'],
    };

    pwCall($admin['token'], $tenant, 'POST', PW_URI."/{$ws}/members", ['user_id' => $user, 'role' => 'MEMBER'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'workspace_member_not_found');
    expect(Fx::db()->table('workspace_members')->where('workspace_id', $ws)->count())->toBe(0);
})->with(['SUSPENDED', 'INVITED', 'unknown', 'of another tenant', 'left the tenant'])->group('auth', 'tenant');

it('answers 409 workspace_member_exists for someone already in, and 422 for a bad role', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $person = pwBystander($tenant);
    Fx::workspaceMember($tenant, $ws, $person['tu'], 'MEMBER');

    pwCall($admin['token'], $tenant, 'POST', PW_URI."/{$ws}/members", ['user_id' => $person['user'], 'role' => 'OWNER'])
        ->assertStatus(409)->assertJsonPath('error.code', 'workspace_member_exists');
    pwCall($admin['token'], $tenant, 'POST', PW_URI."/{$ws}/members", ['user_id' => $person['user'], 'role' => 'ADMIN'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    pwCall($admin['token'], $tenant, 'PATCH', PW_URI."/{$ws}/members/{$person['user']}", ['role' => 'owner'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    expect(pwRole($tenant, $ws, $person['tu']))->toBe('MEMBER');
})->group('auth');

it('changes a role with an audit entry, writes nothing for the same role, and 404 for someone not in it', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $person = pwBystander($tenant);
    Fx::workspaceMember($tenant, $ws, $person['tu'], 'MEMBER');

    pwCall($admin['token'], $tenant, 'PATCH', PW_URI."/{$ws}/members/{$person['user']}", ['role' => 'VIEWER'])->assertOk()->assertJsonPath('data.role', 'VIEWER');
    pwCall($admin['token'], $tenant, 'PATCH', PW_URI."/{$ws}/members/{$person['user']}", ['role' => 'VIEWER'])->assertOk();

    expect(pwRole($tenant, $ws, $person['tu']))->toBe('VIEWER')
        ->and(pwAuditActions($ws))->toBe(['project_workspace.member_role_changed']);
    $audit = Fx::db()->table('audit_logs')->where('action', 'project_workspace.member_role_changed')->firstOrFail();
    expect(json_decode($audit->old_values, true))->toEqual(['user_id' => $person['user'], 'role' => 'MEMBER'])
        ->and(json_decode($audit->new_values, true))->toEqual(['user_id' => $person['user'], 'role' => 'VIEWER']);

    pwCall($admin['token'], $tenant, 'PATCH', PW_URI."/{$ws}/members/".PW_MISSING, ['role' => 'VIEWER'])->assertNotFound();
    pwCall($admin['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/".PW_MISSING)->assertNotFound();
})->group('auth');

it('takes a person out with an audit entry, and they lose the workspace on their next request', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $member = pwPerson($tenant, PW_PARTICIPANT);
    $ws = Fx::workspace($tenant, 'MOBILE');
    Fx::workspaceMember($tenant, $ws, $member['tu'], 'MEMBER');

    pwCall($member['token'], $tenant, 'GET', PW_URI.'/'.$ws)->assertOk();
    pwCall($admin['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/{$member['user']}")->assertNoContent();

    expect(pwRole($tenant, $ws, $member['tu']))->toBeNull()
        ->and(pwAuditActions($ws))->toBe(['project_workspace.member_removed']);
    pwCall($member['token'], $tenant, 'GET', PW_URI.'/'.$ws)->assertForbidden();
})->group('auth', 'scope');

// --- The last active owner --------------------------------------------------------------------------------------

it('keeps the last active owner, for TENANT scope as well, by role change and by removal', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $owner = pwBystander($tenant);
    Fx::workspaceMember($tenant, $ws, $owner['tu'], 'OWNER');

    pwCall($admin['token'], $tenant, 'PATCH', PW_URI."/{$ws}/members/{$owner['user']}", ['role' => 'MEMBER'])
        ->assertStatus(409)->assertJsonPath('error.code', 'workspace_last_owner');
    pwCall($admin['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/{$owner['user']}")
        ->assertStatus(409)->assertJsonPath('error.code', 'workspace_last_owner');

    expect(pwRole($tenant, $ws, $owner['tu']))->toBe('OWNER')
        ->and(pwAuditActions($ws))->toBe([]);
})->group('auth');

it('does not count a suspended or departed owner as the other owner', function (string $how) {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $owner = pwBystander($tenant);
    $other = pwBystander($tenant);
    Fx::workspaceMember($tenant, $ws, $owner['tu'], 'OWNER');
    Fx::workspaceMember($tenant, $ws, $other['tu'], 'OWNER');
    Fx::db()->table('tenant_users')->where('id', $other['tu'])->update($how === 'suspended' ? ['status' => 'SUSPENDED'] : ['deleted_at' => now()]);

    pwCall($admin['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/{$owner['user']}")
        ->assertStatus(409)->assertJsonPath('error.code', 'workspace_last_owner');
})->with(['suspended', 'soft-deleted'])->group('auth');

it('lets an owner go while another active owner stays, and lets a suspended owner go whatever is left', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $a = pwBystander($tenant);
    $b = pwBystander($tenant);
    $c = pwBystander($tenant, 'SUSPENDED');
    foreach ([$a, $b, $c] as $p) {
        Fx::workspaceMember($tenant, $ws, $p['tu'], 'OWNER');
    }

    pwCall($admin['token'], $tenant, 'PATCH', PW_URI."/{$ws}/members/{$a['user']}", ['role' => 'MEMBER'])->assertOk();
    // b is now the last active owner; the suspended one is no stand-in, but can be taken out.
    pwCall($admin['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/{$b['user']}")->assertStatus(409);
    pwCall($admin['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/{$c['user']}")->assertNoContent();
    expect(pwRole($tenant, $ws, $b['tu']))->toBe('OWNER')
        ->and(pwRole($tenant, $ws, $c['tu']))->toBeNull();
})->group('auth');

it('lets the last active owner step down once another person is made owner, also as a PARTICIPANT owner on themself', function () {
    $tenant = Fx::tenant();
    $owner = pwPerson($tenant, PW_PARTICIPANT);
    $ws = Fx::workspace($tenant, 'MOBILE');
    Fx::workspaceMember($tenant, $ws, $owner['tu'], 'OWNER');
    $next = pwBystander($tenant);

    pwCall($owner['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/{$owner['user']}")->assertStatus(409);
    pwCall($owner['token'], $tenant, 'POST', PW_URI."/{$ws}/members", ['user_id' => $next['user'], 'role' => 'OWNER'])->assertCreated();
    pwCall($owner['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/{$owner['user']}")->assertNoContent();

    // Out of it, they reach it no more.
    pwCall($owner['token'], $tenant, 'GET', PW_URI.'/'.$ws)->assertForbidden();
})->group('auth', 'scope');

it('locks the workspace row before it counts the owners', function () {
    $tenant = Fx::tenant();
    $admin = pwPerson($tenant, PW_ADMIN);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $a = pwBystander($tenant);
    $b = pwBystander($tenant);
    Fx::workspaceMember($tenant, $ws, $a['tu'], 'OWNER');
    Fx::workspaceMember($tenant, $ws, $b['tu'], 'OWNER');
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = strtolower($query->sql);
    });

    pwCall($admin['token'], $tenant, 'DELETE', PW_URI."/{$ws}/members/{$a['user']}")->assertNoContent();

    $lock = array_key_first(array_filter($log, fn ($sql) => str_contains($sql, 'from "workspaces"') && str_contains($sql, 'for update')));
    $count = array_key_first(array_filter($log, fn ($sql) => str_contains($sql, 'count(*)') && str_contains($sql, 'workspace_members')));
    expect($lock)->not->toBeNull()
        ->and($count)->not->toBeNull()
        ->and((int) $lock < (int) $count)->toBeTrue();
})->group('auth');

// --- Queries ----------------------------------------------------------------------------------------------------

it('reads the workspace list and the people of a workspace with a constant number of queries', function (string $scope) {
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    $tenant = Fx::tenant();
    $caller = pwPerson($tenant, $scope === 'TENANT' ? PW_ADMIN : PW_PARTICIPANT);
    $ws = Fx::workspace($tenant, 'MOBILE');
    Fx::workspaceMember($tenant, $ws, $caller['tu'], 'OWNER');
    pwBystander($tenant);
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        // PARTICIPANT narrows by the list of the caller's workspaces: one placeholder each, still one statement.
        $log[] = preg_replace('/\(\?(, \?)*\)/', '(?...)', $query->sql);
    });
    $queries = function (string $uri) use ($caller, $tenant, &$log): array {
        $before = count($log);
        pwCall($caller['token'], $tenant, 'GET', $uri.'?per_page=100')->assertOk();

        return array_slice($log, $before);
    };
    $lists = [PW_URI, PW_URI."/{$ws}/members", PW_URI."/{$ws}/member-candidates"];

    // The first call of each warms what is cached for the person; the second is the count to compare.
    foreach ($lists as $uri) {
        $queries($uri);
    }
    $few = array_map($queries, $lists);

    foreach (range(1, 30) as $i) {
        $more = Fx::workspace($tenant, "MORE-{$i}");
        Fx::workspaceMember($tenant, $more, $caller['tu'], 'MEMBER');
        Fx::workspaceMember($tenant, $ws, pwBystander($tenant, $i % 3 === 0 ? 'SUSPENDED' : 'ACTIVE')['tu'], 'MEMBER');
        pwBystander($tenant);
    }
    $many = array_map($queries, $lists);
    Carbon::setTestNow();

    expect($many)->toBe($few)
        ->and(pwCall($caller['token'], $tenant, 'GET', PW_URI.'?per_page=100')->json('meta.total'))->toBe(31);
})->with(['TENANT', 'PARTICIPANT'])->group('auth', 'scope');
