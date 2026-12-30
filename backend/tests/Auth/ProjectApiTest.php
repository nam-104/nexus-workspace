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

// Task P3-02, step 2.3: /projects, their status, archiving and restoring. Every case runs through the HTTP API, as a
// person with a phone token, so the middleware, the request validation, the scope and the roles all count.

const PRJ_URI = '/api/v1/projects';

const PRJ_MISSING = '0198a1c2-0000-7000-8000-0000000000ff';

const PRJ_CODES = ['project.create', 'project.view', 'project.update', 'project.delete', 'project.manage_members'];

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function prjCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * A person of the tenant (no employee) holding every project.* permission at $scope (or the grants given), their
 * tenant_users id and a phone token.
 *
 * @param  array<string, string>|null  $grants
 * @return array{user: string, tu: string, token: string}
 */
function prjPerson(string $tenant, ?string $scope, ?array $grants = null): array
{
    $grants ??= $scope === null ? [] : array_fill_keys(PRJ_CODES, $scope);
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');

    return ['user' => (string) $user->id, 'tu' => $tu, 'token' => ScopeFixtures::token($user)];
}

/** @return list<string> the actions of the audit entries about a project, oldest first */
function prjAudit(string $project): array
{
    return array_values(array_map('strval', Fx::db()->table('audit_logs')->where('resource_type', 'project')->where('resource_id', $project)->orderBy('created_at')->pluck('action')->all()));
}

/** The row of the project as the database holds it, soft-deleted or not. */
function prjRow(string $project): stdClass
{
    return Fx::db()->table('projects')->where('id', $project)->sole();
}

// --- Create ----------------------------------------------------------------------------------------------------

it('creates a PLANNED project, makes its creator the MANAGER when they are in the workspace, and writes an audit entry', function () {
    $tenant = Fx::tenant();
    $admin = prjPerson($tenant, 'TENANT');
    $ws = Fx::workspace($tenant, 'WS');
    Fx::workspaceMember($tenant, $ws, $admin['tu'], 'MEMBER');

    $response = prjCall($admin['token'], $tenant, 'POST', PRJ_URI, ['workspace_id' => $ws, 'code' => 'MOB', 'name' => 'Mobile', 'description' => 'Apps'])->assertCreated();
    $id = (string) $response->json('data.id');

    expect(array_keys($response->json('data')))->toBe(['id', 'workspace_id', 'code', 'name', 'description', 'status', 'status_before_archive', 'created_by', 'created_at', 'updated_at', 'abilities'])
        ->and($response->json('data.status'))->toBe('PLANNED')
        ->and($response->json('data.created_by'))->toBe($admin['user'])
        ->and(Fx::db()->table('project_members')->where('project_id', $id)->get(['tenant_user_id', 'role'])->map(fn ($r) => [$r->tenant_user_id, $r->role])->all())->toBe([[$admin['tu'], 'MANAGER']]);

    $audit = Fx::db()->table('audit_logs')->where('action', 'project.created')->sole();
    expect($audit->resource_id)->toBe($id)
        ->and(json_decode($audit->new_values, true))->toEqual(['workspace_id' => $ws, 'code' => 'MOB', 'name' => 'Mobile', 'description' => 'Apps', 'manager_user_id' => $admin['user']]);
})->group('auth', 'tenant');

it('does not put a creator with TENANT scope alone in the project, as they are not in its workspace', function (string $state) {
    $tenant = Fx::tenant();
    $admin = prjPerson($tenant, 'TENANT');
    $ws = Fx::workspace($tenant, 'WS');
    if ($state === 'suspended in the workspace list') {
        // Their row stays in workspace_members, but a member who is not ACTIVE is no member (P3-01).
        Fx::workspaceMember($tenant, $ws, $admin['tu'], 'OWNER');
        Fx::db()->table('tenant_users')->where('id', $admin['tu'])->update(['status' => 'SUSPENDED']);
    }

    $response = prjCall($admin['token'], $tenant, 'POST', PRJ_URI, ['workspace_id' => $ws, 'code' => 'MOB', 'name' => 'Mobile']);

    if ($state === 'suspended in the workspace list') {
        $response->assertForbidden(); // the tenant middleware turns a suspended person away first

        return;
    }
    $response->assertCreated();
    expect(Fx::db()->table('project_members')->count())->toBe(0)
        ->and(json_decode((string) Fx::db()->table('audit_logs')->where('action', 'project.created')->value('new_values'), true)['manager_user_id'])->toBeNull();
})->with(['not in the workspace', 'suspended in the workspace list'])->group('auth', 'scope');

it('lets an OWNER or a MEMBER of the workspace create with PARTICIPANT scope, and refuses a VIEWER and someone outside', function (?string $role, int $status) {
    $tenant = Fx::tenant();
    $person = prjPerson($tenant, 'PARTICIPANT');
    $ws = Fx::workspace($tenant, 'WS');
    if ($role !== null) {
        Fx::workspaceMember($tenant, $ws, $person['tu'], $role);
    }

    $response = prjCall($person['token'], $tenant, 'POST', PRJ_URI, ['workspace_id' => $ws, 'code' => 'MOB', 'name' => 'Mobile'])->assertStatus($status);

    if ($status === 201) {
        expect(Fx::db()->table('project_members')->where('project_id', $response->json('data.id'))->value('role'))->toBe('MANAGER');
    } else {
        expect(Fx::db()->table('projects')->count())->toBe(0);
    }
})->with([
    'OWNER' => ['OWNER', 201],
    'MEMBER' => ['MEMBER', 201],
    'VIEWER' => ['VIEWER', 403],
    'not in it' => [null, 403],
])->group('auth', 'scope', 'rbac');

it('refuses create without project.create', function () {
    $tenant = Fx::tenant();
    $person = prjPerson($tenant, null, ['project.view' => 'TENANT']);

    prjCall($person['token'], $tenant, 'POST', PRJ_URI, ['workspace_id' => Fx::workspace($tenant), 'code' => 'X', 'name' => 'X'])->assertForbidden();
    expect(Fx::db()->table('projects')->count())->toBe(0);
})->group('auth', 'rbac');

it('answers 422 workspace_not_found for a missing, soft-deleted or foreign workspace', function () {
    $tenant = Fx::tenant();
    $admin = prjPerson($tenant, 'TENANT');
    $gone = Fx::workspace($tenant, 'GONE');
    Fx::db()->table('workspaces')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::workspace(Fx::tenant(), 'FOREIGN');

    foreach ([PRJ_MISSING, $gone, $foreign] as $ws) {
        prjCall($admin['token'], $tenant, 'POST', PRJ_URI, ['workspace_id' => $ws, 'code' => 'X', 'name' => 'X'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'workspace_not_found');
    }
    expect(Fx::db()->table('projects')->count())->toBe(0);
})->group('auth', 'tenant');

it('answers 409 project_code_taken for a live code of the tenant in any workspace, whatever the letter case', function () {
    $tenant = Fx::tenant();
    $admin = prjPerson($tenant, 'TENANT');
    $one = Fx::workspace($tenant, 'ONE');
    $two = Fx::workspace($tenant, 'TWO');
    $old = Fx::project($tenant, $one, 'mob');
    $create = fn () => prjCall($admin['token'], $tenant, 'POST', PRJ_URI, ['workspace_id' => $two, 'code' => 'MOB', 'name' => 'Mobile']);

    $create()->assertStatus(409)->assertJsonPath('error.code', 'project_code_taken');

    Fx::db()->table('projects')->where('id', $old)->update(['deleted_at' => now()]);
    $create()->assertCreated();
    // Another tenant has a code of its own.
    $other = Fx::tenant();
    $otherAdmin = prjPerson($other, 'TENANT');
    prjCall($otherAdmin['token'], $other, 'POST', PRJ_URI, ['workspace_id' => Fx::workspace($other), 'code' => 'MOB', 'name' => 'Mobile'])->assertCreated();
})->group('auth', 'tenant');

it('refuses bad input with validation_failed, creating nothing', function (array $body, string $field) {
    $tenant = Fx::tenant();
    $admin = prjPerson($tenant, 'TENANT');
    $body += ['workspace_id' => Fx::workspace($tenant)];

    prjCall($admin['token'], $tenant, 'POST', PRJ_URI, array_filter($body, fn ($v) => $v !== '__unset'))
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => [$field]]]]);
    expect(Fx::db()->table('projects')->count())->toBe(0);
})->with([
    'no code' => [['name' => 'X'], 'code'],
    'lower-case code' => [['code' => 'mob', 'name' => 'X'], 'code'],
    'no name' => [['code' => 'X'], 'name'],
    'workspace not a uuid' => [['code' => 'X', 'name' => 'X', 'workspace_id' => 'nope'], 'workspace_id'],
    'no workspace' => [['code' => 'X', 'name' => 'X', 'workspace_id' => '__unset'], 'workspace_id'],
    'description too long' => [['code' => 'X', 'name' => 'X', 'description' => str_repeat('a', 5001)], 'description'],
    'NUL in the description' => [['code' => 'X', 'name' => 'X', 'description' => "a\0b"], 'description'],
])->group('auth');

it('refuses a NUL in the description on a change too, which the database could not hold', function () {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant), 'X', 'ACTIVE');

    prjCall(prjPerson($tenant, 'TENANT')['token'], $tenant, 'PATCH', PRJ_URI.'/'.$project, ['description' => "a\0b"])
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => ['description']]]]);
})->group('auth');

// --- List and show ----------------------------------------------------------------------------------------------

/**
 * alpha (A1, A2, A3 archived), beta (B1), and a project of another tenant. ann is OWNER of alpha; bob is MEMBER of alpha
 * and in A1; cat is VIEWER of alpha only.
 *
 * @return array{tenant: string, ws: array<string, string>, p: array<string, string>, people: array<string, array{user: string, tu: string, token: string}>}
 */
function prjWorld(): array
{
    $tenant = Fx::tenant();
    $ws = ['alpha' => Fx::workspace($tenant, 'alpha'), 'beta' => Fx::workspace($tenant, 'beta')];
    $p = [
        'A1' => Fx::project($tenant, $ws['alpha'], 'A1', 'ACTIVE'),
        'A2' => Fx::project($tenant, $ws['alpha'], 'A2'),
        'A3' => Fx::project($tenant, $ws['alpha'], 'A3', 'ARCHIVED', 'COMPLETED'),
        'B1' => Fx::project($tenant, $ws['beta'], 'B1', 'ACTIVE'),
    ];
    $other = Fx::tenant();
    Fx::project($other, Fx::workspace($other), 'X1');
    $people = [];
    foreach (['ann' => 'OWNER', 'bob' => 'MEMBER', 'cat' => 'VIEWER'] as $name => $role) {
        $people[$name] = prjPerson($tenant, 'PARTICIPANT');
        Fx::workspaceMember($tenant, $ws['alpha'], $people[$name]['tu'], $role);
    }
    Fx::projectMember($tenant, $p['A1'], $people['bob']['tu'], 'MEMBER');
    $people['admin'] = prjPerson($tenant, 'TENANT');

    return compact('tenant', 'ws', 'p', 'people');
}

it('lists every project for TENANT, and for PARTICIPANT the ones the person is in or owns the workspace of', function (string $who, array $codes) {
    $world = prjWorld();

    $listed = prjCall($world['people'][$who]['token'], $world['tenant'], 'GET', PRJ_URI.'?sort=code')->assertOk()->json('data');

    expect(array_column((array) $listed, 'code'))->toBe($codes);
})->with([
    'admin' => ['admin', ['A1', 'A2', 'A3', 'B1']],
    'owner of alpha' => ['ann', ['A1', 'A2', 'A3']],
    'member of alpha, in A1' => ['bob', ['A1']],
    'viewer of alpha' => ['cat', []],
])->group('auth', 'scope', 'tenant');

it('filters by workspace, status, code and name, only ever narrowing, and refuses an unknown status or a bad uuid', function () {
    $world = prjWorld();
    $admin = $world['people']['admin']['token'];
    $codes = fn (string $query, string $token) => array_column((array) prjCall($token, $world['tenant'], 'GET', PRJ_URI.'?sort=code&'.$query)->assertOk()->json('data'), 'code');

    expect($codes('filter[workspace_id]='.$world['ws']['alpha'], $admin))->toBe(['A1', 'A2', 'A3'])
        ->and($codes('filter[status]=ACTIVE', $admin))->toBe(['A1', 'B1'])
        ->and($codes('filter[status]=ARCHIVED', $admin))->toBe(['A3'])
        ->and($codes('filter[code]=B1', $admin))->toBe(['B1'])
        ->and($codes('filter[name]=Project A2', $admin))->toBe(['A2'])
        // bob reaches A1 only: a filter on beta does not open B1.
        ->and($codes('filter[workspace_id]='.$world['ws']['beta'], $world['people']['bob']['token']))->toBe([]);

    prjCall($admin, $world['tenant'], 'GET', PRJ_URI.'?filter[status]=DONE')->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    prjCall($admin, $world['tenant'], 'GET', PRJ_URI.'?filter[workspace_id]=nope')->assertUnprocessable();
    prjCall($admin, $world['tenant'], 'GET', PRJ_URI.'?sort=description')->assertUnprocessable();
})->group('auth', 'scope');

it('shows a project in scope, 403 outside it, 404 for one that is missing, deleted or of another tenant', function () {
    $world = prjWorld();
    $bob = $world['people']['bob']['token'];
    $gone = Fx::project($world['tenant'], $world['ws']['alpha'], 'GONE');
    Fx::db()->table('projects')->where('id', $gone)->update(['deleted_at' => now()]);
    $foreign = Fx::db()->table('projects')->where('code', 'X1')->value('id');

    prjCall($bob, $world['tenant'], 'GET', PRJ_URI.'/'.$world['p']['A1'])->assertOk()->assertJsonPath('data.code', 'A1');
    prjCall($bob, $world['tenant'], 'GET', PRJ_URI.'/'.$world['p']['A2'])->assertForbidden();
    foreach ([PRJ_MISSING, $gone, $foreign] as $id) {
        prjCall($bob, $world['tenant'], 'GET', PRJ_URI.'/'.$id)->assertNotFound();
    }
})->group('auth', 'scope', 'tenant');

// --- Update -----------------------------------------------------------------------------------------------------

it('changes the name and description sent, with the old and new values in the audit entry, and writes nothing when nothing differs', function () {
    $world = prjWorld();
    $admin = $world['people']['admin']['token'];
    $a1 = $world['p']['A1'];
    Fx::db()->table('projects')->where('id', $a1)->update(['description' => 'Old']);

    prjCall($admin, $world['tenant'], 'PATCH', PRJ_URI.'/'.$a1, ['name' => 'Apps', 'description' => null])->assertOk()
        ->assertJsonPath('data.name', 'Apps')->assertJsonPath('data.description', null)->assertJsonPath('data.code', 'A1');

    $audit = Fx::db()->table('audit_logs')->where('action', 'project.updated')->sole();
    expect(json_decode($audit->old_values, true))->toEqual(['name' => 'Project A1', 'description' => 'Old'])
        ->and(json_decode($audit->new_values, true))->toEqual(['name' => 'Apps', 'description' => null]);

    prjCall($admin, $world['tenant'], 'PATCH', PRJ_URI.'/'.$a1, ['name' => 'Apps'])->assertOk();
    expect(prjAudit($a1))->toBe(['project.updated']);
})->group('auth');

it('never changes the code, the workspace or the status through PATCH, and wants at least one field', function (array $body, string $field) {
    $world = prjWorld();

    prjCall($world['people']['admin']['token'], $world['tenant'], 'PATCH', PRJ_URI.'/'.$world['p']['A1'], $body)
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => [$field]]]]);

    $row = prjRow($world['p']['A1']);
    expect(Fx::db()->table('projects')->where('id', $world['p']['A1'])->value('code'))->toBe('A1')
        ->and($row->status)->toBe('ACTIVE')
        ->and(Fx::db()->table('projects')->where('id', $world['p']['A1'])->value('workspace_id'))->toBe($world['ws']['alpha']);
})->with(fn () => [
    'code' => [['name' => 'X', 'code' => 'NEW'], 'code'],
    'workspace' => [['name' => 'X', 'workspace_id' => PRJ_MISSING], 'workspace_id'],
    'status' => [['name' => 'X', 'status' => 'COMPLETED'], 'status'],
    'nothing' => [[], 'name'],
])->group('auth', 'sec');

it('lets only the MANAGER of a project or the OWNER of its workspace change it with PARTICIPANT scope', function (string $who, int $status) {
    $world = prjWorld();
    $a1 = $world['p']['A1'];
    $people = $world['people'];
    $people['manager'] = prjPerson($world['tenant'], 'PARTICIPANT');
    Fx::workspaceMember($world['tenant'], $world['ws']['alpha'], $people['manager']['tu'], 'MEMBER');
    Fx::projectMember($world['tenant'], $a1, $people['manager']['tu'], 'MANAGER');
    $people['viewer'] = prjPerson($world['tenant'], 'PARTICIPANT');
    Fx::workspaceMember($world['tenant'], $world['ws']['alpha'], $people['viewer']['tu'], 'MEMBER');
    Fx::projectMember($world['tenant'], $a1, $people['viewer']['tu'], 'VIEWER');
    $token = $people[$who]['token'];

    prjCall($token, $world['tenant'], 'PATCH', PRJ_URI.'/'.$a1, ['name' => 'New'])->assertStatus($status);
    prjCall($token, $world['tenant'], 'POST', PRJ_URI."/{$a1}/status", ['status' => 'ON_HOLD'])->assertStatus($status);
    prjCall($token, $world['tenant'], 'POST', PRJ_URI."/{$a1}/archive")->assertStatus($status);
    prjCall($token, $world['tenant'], 'POST', PRJ_URI."/{$a1}/restore")->assertStatus($status);
    prjCall($token, $world['tenant'], 'DELETE', PRJ_URI.'/'.$a1)->assertStatus($status === 200 ? 204 : $status);
})->with([
    'MANAGER of the project' => ['manager', 200],
    'OWNER of the workspace, in no project' => ['ann', 200],
    'MEMBER of the project' => ['bob', 403],
    'VIEWER of the project' => ['viewer', 403],
    'VIEWER of the workspace' => ['cat', 403],
])->group('auth', 'scope', 'rbac');

// --- Status, archive, restore -----------------------------------------------------------------------------------

it('moves the status as the table allows, with an audit entry, and refuses the rest with the moves that are allowed', function (string $from, string $to, bool $allowed) {
    $world = prjWorld();
    $project = Fx::project($world['tenant'], $world['ws']['alpha'], 'S', $from);

    $response = prjCall($world['people']['admin']['token'], $world['tenant'], 'POST', PRJ_URI."/{$project}/status", ['status' => $to]);

    if ($allowed) {
        $response->assertOk()->assertJsonPath('data.status', $to);
        expect(prjAudit($project))->toBe(['project.status_changed']);
        $audit = Fx::db()->table('audit_logs')->where('action', 'project.status_changed')->sole();
        expect(json_decode($audit->old_values, true))->toEqual(['status' => $from])
            ->and(json_decode($audit->new_values, true))->toEqual(['status' => $to]);
    } else {
        $response->assertStatus(409)->assertJsonPath('error.code', 'project_status_invalid')
            ->assertJsonPath('error.details.from', $from)->assertJsonPath('error.details.to', $to);
        expect(prjRow($project)->status)->toBe($from)->and(prjAudit($project))->toBe([]);
    }
})->with([
    'planned to active' => ['PLANNED', 'ACTIVE', true],
    'active to on hold' => ['ACTIVE', 'ON_HOLD', true],
    'active to completed' => ['ACTIVE', 'COMPLETED', true],
    'on hold to active' => ['ON_HOLD', 'ACTIVE', true],
    'completed to active (opened again)' => ['COMPLETED', 'ACTIVE', true],
    'planned to completed' => ['PLANNED', 'COMPLETED', false],
    'planned to on hold' => ['PLANNED', 'ON_HOLD', false],
    'active to planned' => ['ACTIVE', 'PLANNED', false],
    'on hold to completed' => ['ON_HOLD', 'COMPLETED', false],
    'completed to on hold' => ['COMPLETED', 'ON_HOLD', false],
    'the same status' => ['ACTIVE', 'ACTIVE', false],
])->group('auth');

it('refuses ARCHIVED and unknown statuses on the status endpoint: archiving has its own', function (string $status) {
    $world = prjWorld();

    prjCall($world['people']['admin']['token'], $world['tenant'], 'POST', PRJ_URI.'/'.$world['p']['A1'].'/status', ['status' => $status])
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    expect(prjRow($world['p']['A1'])->status)->toBe('ACTIVE');
})->with(['ARCHIVED', 'DONE', 'active', ''])->group('auth');

it('archives from any status, keeps what it left, and restores to it', function (string $from) {
    $world = prjWorld();
    $admin = $world['people']['admin']['token'];
    $project = Fx::project($world['tenant'], $world['ws']['alpha'], 'S', $from);

    prjCall($admin, $world['tenant'], 'POST', PRJ_URI."/{$project}/archive")->assertOk()
        ->assertJsonPath('data.status', 'ARCHIVED')->assertJsonPath('data.status_before_archive', $from);
    prjCall($admin, $world['tenant'], 'POST', PRJ_URI."/{$project}/restore")->assertOk()
        ->assertJsonPath('data.status', $from)->assertJsonPath('data.status_before_archive', null);

    expect(prjAudit($project))->toBe(['project.archived', 'project.restored']);
    $logs = Fx::db()->table('audit_logs')->where('resource_id', $project)->orderBy('created_at')->get();
    expect(json_decode($logs[0]->old_values, true))->toEqual(['status' => $from])
        ->and(json_decode($logs[1]->new_values, true))->toEqual(['status' => $from]);
})->with(['PLANNED', 'ACTIVE', 'ON_HOLD', 'COMPLETED'])->group('auth');

it('keeps an archived project read-only, restorable and deletable', function () {
    $world = prjWorld();
    $admin = $world['people']['admin']['token'];
    $a3 = $world['p']['A3'];

    prjCall($admin, $world['tenant'], 'PATCH', PRJ_URI.'/'.$a3, ['name' => 'X'])->assertStatus(409)->assertJsonPath('error.code', 'project_archived');
    prjCall($admin, $world['tenant'], 'POST', PRJ_URI."/{$a3}/status", ['status' => 'ACTIVE'])->assertStatus(409)->assertJsonPath('error.code', 'project_archived');
    prjCall($admin, $world['tenant'], 'POST', PRJ_URI."/{$a3}/archive")->assertStatus(409)->assertJsonPath('error.code', 'project_archived');
    prjCall($admin, $world['tenant'], 'POST', PRJ_URI.'/'.$world['p']['A1'].'/restore')->assertStatus(409)->assertJsonPath('error.code', 'project_not_archived');
    expect(prjRow($a3)->name)->toBe('Project A3')->and(prjAudit($a3))->toBe([]);

    prjCall($admin, $world['tenant'], 'DELETE', PRJ_URI.'/'.$a3)->assertNoContent();
    expect(prjRow($a3)->deleted_at)->not->toBeNull()->and(prjAudit($a3))->toBe(['project.deleted']);
})->group('auth');

// --- Delete -----------------------------------------------------------------------------------------------------

it('soft-deletes a project with an audit entry, frees its code, and its people lose it on their next request', function () {
    $world = prjWorld();
    $a1 = $world['p']['A1'];
    $bob = $world['people']['bob']['token'];

    prjCall($bob, $world['tenant'], 'GET', PRJ_URI.'/'.$a1)->assertOk();
    prjCall($world['people']['ann']['token'], $world['tenant'], 'DELETE', PRJ_URI.'/'.$a1)->assertNoContent();

    expect(prjRow($a1)->deleted_at)->not->toBeNull()
        ->and(Fx::db()->table('project_members')->where('project_id', $a1)->count())->toBe(1) // the rows stay
        ->and(prjAudit($a1))->toBe(['project.deleted']);
    prjCall($bob, $world['tenant'], 'GET', PRJ_URI)->assertJsonCount(0, 'data');
    prjCall($world['people']['admin']['token'], $world['tenant'], 'POST', PRJ_URI, ['workspace_id' => $world['ws']['beta'], 'code' => 'A1', 'name' => 'Again'])->assertCreated();
})->group('auth', 'scope');

// --- Locks and queries -----------------------------------------------------------------------------------------

it('locks the workspace before it makes a project, and the project before it changes it', function () {
    $world = prjWorld();
    $admin = $world['people']['admin']['token'];
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = strtolower($query->sql);
    });
    // A plain closure: an arrow function would hold the log as it was when it was made (empty).
    $first = function (string ...$needles) use (&$log): ?int {
        return array_key_first(array_filter($log, fn ($sql) => array_reduce($needles, fn ($all, $n) => $all && str_contains($sql, $n), true)));
    };

    prjCall($admin, $world['tenant'], 'POST', PRJ_URI, ['workspace_id' => $world['ws']['beta'], 'code' => 'NEW', 'name' => 'New'])->assertCreated();
    $lock = $first('from "workspaces"', 'for update');
    $insert = $first('insert into "projects"');
    expect($lock)->not->toBeNull()->and($insert)->not->toBeNull()->and((int) $lock < (int) $insert)->toBeTrue();

    $log = [];
    prjCall($admin, $world['tenant'], 'POST', PRJ_URI.'/'.$world['p']['A1'].'/status', ['status' => 'ON_HOLD'])->assertOk();
    $lock = $first('from "projects"', 'for update');
    $update = $first('update "projects"');
    expect($lock)->not->toBeNull()->and($update)->not->toBeNull()->and((int) $lock < (int) $update)->toBeTrue();
})->group('auth');

it('reads the project list with a constant number of queries', function (string $scope) {
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    $tenant = Fx::tenant();
    $caller = prjPerson($tenant, $scope);
    $ws = Fx::workspace($tenant, 'WS');
    Fx::workspaceMember($tenant, $ws, $caller['tu'], 'OWNER');
    Fx::project($tenant, $ws, 'FIRST');
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        // PARTICIPANT narrows by the list of the caller's projects: one placeholder each, still one statement.
        $log[] = preg_replace('/\(\?(, \?)*\)/', '(?...)', $query->sql);
    });
    $queries = function () use ($caller, $tenant, &$log): array {
        $before = count($log);
        prjCall($caller['token'], $tenant, 'GET', PRJ_URI.'?per_page=100')->assertOk();

        return array_slice($log, $before);
    };

    $queries(); // warms what is cached for the person
    $few = $queries();
    foreach (range(1, 30) as $i) {
        $project = Fx::project($tenant, $ws, "MORE-{$i}", $i % 2 === 0 ? 'ACTIVE' : 'PLANNED');
        Fx::projectMember($tenant, $project, Fx::membership($tenant, (string) User::factory()->create()->id), 'MEMBER');
    }
    $many = $queries();
    Carbon::setTestNow();

    expect($many)->toBe($few)
        ->and(prjCall($caller['token'], $tenant, 'GET', PRJ_URI.'?per_page=100')->json('meta.total'))->toBe(31);
})->with(['TENANT', 'PARTICIPANT'])->group('auth', 'scope');

// --- Members (step 2.4) -----------------------------------------------------------------------------------------

/**
 * A person of the tenant who holds nothing and never signs in here, put in the workspace with $role unless null.
 *
 * @return array{user: string, tu: string}
 */
function prjBystander(string $tenant, ?string $workspace, ?string $role = 'MEMBER', string $status = 'ACTIVE'): array
{
    $user = (string) User::factory()->create()->id;
    $tu = Fx::membership($tenant, $user, $status);
    if ($workspace !== null && $role !== null) {
        Fx::workspaceMember($tenant, $workspace, $tu, $role);
    }

    return ['user' => $user, 'tu' => $tu];
}

function prjMemberRole(string $project, string $tenantUser): ?string
{
    $role = Fx::db()->table('project_members')->where('project_id', $project)->where('tenant_user_id', $tenantUser)->value('role');

    return $role === null ? null : (string) $role;
}

it('lists the people of a project with role and status, archived projects too, and leaves out someone who left the tenant', function () {
    $world = prjWorld();
    $suspended = prjBystander($world['tenant'], $world['ws']['alpha']);
    $left = prjBystander($world['tenant'], $world['ws']['alpha']);
    foreach ([$suspended, $left] as $p) {
        Fx::projectMember($world['tenant'], $world['p']['A3'], $p['tu'], 'VIEWER');
    }
    Fx::projectMember($world['tenant'], $world['p']['A3'], $world['people']['bob']['tu'], 'MANAGER');
    Fx::db()->table('tenant_users')->where('id', $suspended['tu'])->update(['status' => 'SUSPENDED']);
    Fx::db()->table('tenant_users')->where('id', $left['tu'])->update(['deleted_at' => now()]);

    $data = prjCall($world['people']['ann']['token'], $world['tenant'], 'GET', PRJ_URI.'/'.$world['p']['A3'].'/members?sort=role')->assertOk()->json('data');

    expect(array_keys($data[0]))->toBe(['project_id', 'user_id', 'full_name', 'role', 'status', 'created_at'])
        ->and(array_map(fn ($m) => [$m['user_id'], $m['role'], $m['status']], $data))->toBe([
            [$world['people']['bob']['user'], 'MANAGER', 'ACTIVE'],
            [$suspended['user'], 'VIEWER', 'SUSPENDED'],
        ]);
})->group('auth');

it('puts an active member of the workspace in the project, whatever their role there, with an audit entry, and gives them the project at once', function (string $workspaceRole) {
    $world = prjWorld();
    $person = prjPerson($world['tenant'], 'PARTICIPANT');
    Fx::workspaceMember($world['tenant'], $world['ws']['alpha'], $person['tu'], $workspaceRole);
    $a2 = $world['p']['A2'];

    prjCall($person['token'], $world['tenant'], 'GET', PRJ_URI.'/'.$a2)->assertStatus($workspaceRole === 'OWNER' ? 200 : 403);
    prjCall($world['people']['ann']['token'], $world['tenant'], 'POST', PRJ_URI."/{$a2}/members", ['user_id' => $person['user'], 'role' => 'VIEWER'])->assertCreated()
        ->assertJson(['data' => ['project_id' => $a2, 'user_id' => $person['user'], 'role' => 'VIEWER', 'status' => 'ACTIVE']]);

    $audit = Fx::db()->table('audit_logs')->where('action', 'project.member_added')->sole();
    expect(json_decode($audit->new_values, true))->toEqual(['user_id' => $person['user'], 'role' => 'VIEWER']);
    prjCall($person['token'], $world['tenant'], 'GET', PRJ_URI.'/'.$a2)->assertOk();
})->with(['OWNER', 'MEMBER', 'VIEWER'])->group('auth', 'scope');

it('answers 422 project_member_not_in_workspace for someone who is not an active member of the workspace', function (string $case) {
    $world = prjWorld();
    $user = match ($case) {
        'in the tenant, not in the workspace' => prjBystander($world['tenant'], null)['user'],
        'in another workspace of the tenant' => prjBystander($world['tenant'], $world['ws']['beta'])['user'],
        'in the workspace, suspended in the tenant' => prjBystander($world['tenant'], $world['ws']['alpha'], 'MEMBER', 'SUSPENDED')['user'],
        'of another tenant' => prjBystander(Fx::tenant(), null)['user'],
        default => PRJ_MISSING,
    };

    prjCall($world['people']['admin']['token'], $world['tenant'], 'POST', PRJ_URI.'/'.$world['p']['A2'].'/members', ['user_id' => $user, 'role' => 'MEMBER'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'project_member_not_in_workspace');
    expect(Fx::db()->table('project_members')->where('project_id', $world['p']['A2'])->count())->toBe(0);
})->with(['in the tenant, not in the workspace', 'in another workspace of the tenant', 'in the workspace, suspended in the tenant', 'of another tenant', 'unknown'])->group('auth', 'tenant');

it('answers 409 project_member_exists for someone already in, and 422 for a bad role', function () {
    $world = prjWorld();
    $admin = $world['people']['admin']['token'];
    $bob = $world['people']['bob'];
    $a1 = $world['p']['A1'];

    prjCall($admin, $world['tenant'], 'POST', PRJ_URI."/{$a1}/members", ['user_id' => $bob['user'], 'role' => 'MANAGER'])
        ->assertStatus(409)->assertJsonPath('error.code', 'project_member_exists');
    prjCall($admin, $world['tenant'], 'POST', PRJ_URI."/{$a1}/members", ['user_id' => $bob['user'], 'role' => 'OWNER'])->assertUnprocessable();
    prjCall($admin, $world['tenant'], 'PATCH', PRJ_URI."/{$a1}/members/{$bob['user']}", ['role' => 'manager'])->assertUnprocessable();
    expect(prjMemberRole($a1, $bob['tu']))->toBe('MEMBER');
})->group('auth');

it('changes a role with an audit entry, writes nothing for the same role, takes a person out, and 404 for someone not in it', function () {
    $world = prjWorld();
    $admin = $world['people']['admin']['token'];
    $bob = $world['people']['bob'];
    $a1 = $world['p']['A1'];

    prjCall($admin, $world['tenant'], 'PATCH', PRJ_URI."/{$a1}/members/{$bob['user']}", ['role' => 'MANAGER'])->assertOk()->assertJsonPath('data.role', 'MANAGER');
    prjCall($admin, $world['tenant'], 'PATCH', PRJ_URI."/{$a1}/members/{$bob['user']}", ['role' => 'MANAGER'])->assertOk();
    $audit = Fx::db()->table('audit_logs')->where('action', 'project.member_role_changed')->sole();
    expect(json_decode($audit->old_values, true))->toEqual(['user_id' => $bob['user'], 'role' => 'MEMBER'])
        ->and(json_decode($audit->new_values, true))->toEqual(['user_id' => $bob['user'], 'role' => 'MANAGER']);

    // Bob is the only manager; taking him out is allowed (no last manager is kept), and he loses the project at once.
    prjCall($bob['token'], $world['tenant'], 'GET', PRJ_URI.'/'.$a1)->assertOk();
    prjCall($admin, $world['tenant'], 'DELETE', PRJ_URI."/{$a1}/members/{$bob['user']}")->assertNoContent();
    expect(prjMemberRole($a1, $bob['tu']))->toBeNull()
        ->and(prjAudit($a1))->toBe(['project.member_role_changed', 'project.member_removed']);
    prjCall($bob['token'], $world['tenant'], 'GET', PRJ_URI.'/'.$a1)->assertForbidden();

    prjCall($admin, $world['tenant'], 'PATCH', PRJ_URI."/{$a1}/members/".PRJ_MISSING, ['role' => 'VIEWER'])->assertNotFound();
    prjCall($admin, $world['tenant'], 'DELETE', PRJ_URI."/{$a1}/members/".PRJ_MISSING)->assertNotFound();
})->group('auth', 'scope');

it('keeps the people of an archived project as they are, and still lists them', function () {
    $world = prjWorld();
    $admin = $world['people']['admin']['token'];
    $a3 = $world['p']['A3'];
    $bob = $world['people']['bob'];
    Fx::projectMember($world['tenant'], $a3, $bob['tu'], 'MEMBER');
    $cat = $world['people']['cat'];

    prjCall($admin, $world['tenant'], 'POST', PRJ_URI."/{$a3}/members", ['user_id' => $cat['user'], 'role' => 'VIEWER'])->assertStatus(409)->assertJsonPath('error.code', 'project_archived');
    prjCall($admin, $world['tenant'], 'PATCH', PRJ_URI."/{$a3}/members/{$bob['user']}", ['role' => 'MANAGER'])->assertStatus(409)->assertJsonPath('error.code', 'project_archived');
    prjCall($admin, $world['tenant'], 'DELETE', PRJ_URI."/{$a3}/members/{$bob['user']}")->assertStatus(409)->assertJsonPath('error.code', 'project_archived');
    prjCall($admin, $world['tenant'], 'GET', PRJ_URI."/{$a3}/members")->assertOk()->assertJsonCount(1, 'data');

    expect(prjMemberRole($a3, $bob['tu']))->toBe('MEMBER')->and(prjMemberRole($a3, $cat['tu']))->toBeNull()->and(prjAudit($a3))->toBe([]);
})->group('auth');

it('lets only the MANAGER of a project or the OWNER of its workspace manage its people with PARTICIPANT scope', function (string $who, int $status) {
    $world = prjWorld();
    $a1 = $world['p']['A1'];
    $people = $world['people'];
    $people['manager'] = prjPerson($world['tenant'], 'PARTICIPANT');
    Fx::workspaceMember($world['tenant'], $world['ws']['alpha'], $people['manager']['tu'], 'MEMBER');
    Fx::projectMember($world['tenant'], $a1, $people['manager']['tu'], 'MANAGER');
    $newcomer = prjBystander($world['tenant'], $world['ws']['alpha']);
    $token = $people[$who]['token'];

    prjCall($token, $world['tenant'], 'POST', PRJ_URI."/{$a1}/members", ['user_id' => $newcomer['user'], 'role' => 'MEMBER'])->assertStatus($status === 200 ? 201 : $status);
    prjCall($token, $world['tenant'], 'PATCH', PRJ_URI."/{$a1}/members/{$people['bob']['user']}", ['role' => 'VIEWER'])->assertStatus($status);
    prjCall($token, $world['tenant'], 'DELETE', PRJ_URI."/{$a1}/members/{$people['bob']['user']}")->assertStatus($status === 200 ? 204 : $status);
    // Looking needs only the project in reach.
    prjCall($token, $world['tenant'], 'GET', PRJ_URI."/{$a1}/members")->assertStatus($who === 'cat' ? 403 : 200);
})->with([
    'MANAGER of the project' => ['manager', 200],
    'OWNER of the workspace' => ['ann', 200],
    'MEMBER of the project' => ['bob', 403],
    'VIEWER of the workspace, in no project' => ['cat', 403],
])->group('auth', 'scope', 'rbac');

/** Someone who runs both the workspaces and the projects of the tenant (TENANT scope on project_workspace.* and project.*). */
function prjWorkspaceAdmin(string $tenant): string
{
    $codes = [...PRJ_CODES, 'project_workspace.view', 'project_workspace.update', 'project_workspace.delete', 'project_workspace.manage_members'];

    return prjPerson($tenant, null, array_fill_keys($codes, 'TENANT'))['token'];
}

// --- The workspace and its projects (step 2.4) -------------------------------------------------------------------

it('takes someone who leaves a workspace out of every project of it, archived and deleted ones too, and of nothing else', function () {
    $world = prjWorld();
    $person = prjPerson($world['tenant'], 'PARTICIPANT');
    Fx::workspaceMember($world['tenant'], $world['ws']['alpha'], $person['tu'], 'MEMBER');
    Fx::workspaceMember($world['tenant'], $world['ws']['beta'], $person['tu'], 'MEMBER');
    $gone = Fx::project($world['tenant'], $world['ws']['alpha'], 'GONE');
    foreach (['A1' => 'MANAGER', 'A3' => 'VIEWER', 'B1' => 'MEMBER'] as $code => $role) {
        Fx::projectMember($world['tenant'], $world['p'][$code], $person['tu'], $role);
    }
    Fx::projectMember($world['tenant'], $gone, $person['tu'], 'MEMBER');
    Fx::db()->table('projects')->where('id', $gone)->update(['deleted_at' => now()]);

    prjCall(prjWorkspaceAdmin($world['tenant']), $world['tenant'], 'DELETE', '/api/v1/project-workspaces/'.$world['ws']['alpha']."/members/{$person['user']}")->assertNoContent();

    expect(prjMemberRole($world['p']['A1'], $person['tu']))->toBeNull()
        ->and(prjMemberRole($world['p']['A3'], $person['tu']))->toBeNull()
        ->and(prjMemberRole($gone, $person['tu']))->toBeNull()
        ->and(prjMemberRole($world['p']['B1'], $person['tu']))->toBe('MEMBER')
        // bob, in A1 too, stays.
        ->and(prjMemberRole($world['p']['A1'], $world['people']['bob']['tu']))->toBe('MEMBER');

    $removed = Fx::db()->table('audit_logs')->where('action', 'project.member_removed')->orderBy('resource_id')->get();
    expect($removed->pluck('resource_id')->sort()->values()->all())->toBe(collect([$world['p']['A1'], $world['p']['A3'], $gone])->sort()->values()->all());
    foreach ($removed as $entry) {
        expect(json_decode($entry->new_values, true))->toEqual(['reason' => 'removed_from_workspace'])
            ->and(json_decode($entry->old_values, true)['user_id'])->toBe($person['user']);
    }
    prjCall($person['token'], $world['tenant'], 'GET', PRJ_URI.'?sort=code')->assertOk()->assertJsonPath('data.0.code', 'B1')->assertJsonCount(1, 'data');
})->group('auth', 'scope');

it('does not delete a workspace that still holds a project, archived ones included, and deletes it once they are gone', function () {
    $world = prjWorld();
    $ann = prjWorkspaceAdmin($world['tenant']);
    $uri = '/api/v1/project-workspaces/'.$world['ws']['alpha'];

    prjCall($ann, $world['tenant'], 'DELETE', $uri)->assertStatus(409)->assertJsonPath('error.code', 'workspace_has_projects');
    foreach (['A1', 'A2'] as $code) {
        prjCall($ann, $world['tenant'], 'DELETE', PRJ_URI.'/'.$world['p'][$code])->assertNoContent();
    }
    // A3 is archived: still a project of the workspace.
    prjCall($ann, $world['tenant'], 'DELETE', $uri)->assertStatus(409)->assertJsonPath('error.code', 'workspace_has_projects');
    expect(Fx::db()->table('workspaces')->where('id', $world['ws']['alpha'])->value('deleted_at'))->toBeNull();

    prjCall($ann, $world['tenant'], 'DELETE', PRJ_URI.'/'.$world['p']['A3'])->assertNoContent();
    prjCall($ann, $world['tenant'], 'DELETE', $uri)->assertNoContent();
})->group('auth');

it('locks the workspace before the project when it changes the people of a project', function () {
    $world = prjWorld();
    $newcomer = prjBystander($world['tenant'], $world['ws']['alpha']);
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = strtolower($query->sql);
    });

    prjCall($world['people']['admin']['token'], $world['tenant'], 'POST', PRJ_URI.'/'.$world['p']['A1'].'/members', ['user_id' => $newcomer['user'], 'role' => 'MEMBER'])->assertCreated();

    $at = function (string $table) use (&$log): ?int {
        return array_key_first(array_filter($log, fn ($sql) => str_contains($sql, "from \"{$table}\"") && str_contains($sql, 'for update')));
    };
    $insert = array_key_first(array_filter($log, fn ($sql) => str_contains($sql, 'insert into "project_members"')));
    expect($at('workspaces'))->not->toBeNull()
        ->and($at('projects'))->not->toBeNull()
        ->and((int) $at('workspaces') < (int) $at('projects'))->toBeTrue()
        ->and((int) $at('projects') < (int) $insert)->toBeTrue();
})->group('auth');

it('reads the people of a project with a constant number of queries', function () {
    Carbon::setTestNow(Carbon::now());
    $world = prjWorld();
    $ann = $world['people']['ann']['token'];
    $uri = PRJ_URI.'/'.$world['p']['A1'].'/members?per_page=100';
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = preg_replace('/\(\?(, \?)*\)/', '(?...)', $query->sql);
    });
    $queries = function () use ($ann, $world, $uri, &$log): array {
        $before = count($log);
        prjCall($ann, $world['tenant'], 'GET', $uri)->assertOk();

        return array_slice($log, $before);
    };

    $queries();
    $few = $queries();
    foreach (range(1, 30) as $i) {
        Fx::projectMember($world['tenant'], $world['p']['A1'], prjBystander($world['tenant'], $world['ws']['alpha'], 'MEMBER', $i % 3 === 0 ? 'SUSPENDED' : 'ACTIVE')['tu'], 'MEMBER');
    }
    $many = $queries();
    Carbon::setTestNow();

    expect($many)->toBe($few);
})->group('auth');
