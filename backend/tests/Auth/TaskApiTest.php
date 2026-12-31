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

// Task P3-03, steps 3.3 and 3.4: /tasks (create, list, search, show, change, status, assignee, subtasks, labels, delete). Every case runs through the
// HTTP API, as a person with a phone token, so the middleware, the request validation, the scope and the roles all count.
// Expectations are typed in, not computed.

const TSK_URI = '/api/v1/tasks';

const TSK_MISSING = '0198a1c2-0000-7000-8000-0000000000fe';

const TSK_CODES = ['task.create', 'task.view', 'task.update', 'task.delete'];

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function tskCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * A person of the tenant (no employee) holding every task.* permission at $scope (or the grants given), their
 * tenant_users id and a phone token.
 *
 * @param  array<string, string>|null  $grants
 * @return array{user: string, tu: string, token: string}
 */
function tskPerson(string $tenant, ?string $scope, ?array $grants = null): array
{
    $grants ??= $scope === null ? [] : array_fill_keys(TSK_CODES, $scope);
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');

    return ['user' => (string) $user->id, 'tu' => $tu, 'token' => ScopeFixtures::token($user)];
}

/** @return list<string> the actions of the audit entries about a task, oldest first */
function tskAudit(string $task): array
{
    return array_values(array_map('strval', Fx::db()->table('audit_logs')->where('resource_type', 'task')->where('resource_id', $task)->orderBy('created_at')->pluck('action')->all()));
}

/**
 * @param  TestResponse<Response>  $response
 * @return list<string> the codes of a list answer, sorted
 */
function tskCodes(TestResponse $response): array
{
    $codes = array_map('strval', array_column((array) $response->assertOk()->json('data'), 'code'));
    sort($codes);

    return $codes;
}

/**
 * Workspace alpha with projects P (ACTIVE), A (ARCHIVED) and G (soft-deleted); project X of another tenant.
 *
 * - Tasks: P-1 "Sign in with a passkey" made by mgr; P-2 made by solo; P-3 made by mgr and given to solo; P-4
 *   "100% done_ok" made by mem; A-1 made by mem; G-1 made by solo (G is gone); X-1 in the other tenant.
 * - People (task.* at PARTICIPANT unless said): mgr MANAGER of P, A and G; mem MEMBER of P, A and G; vie VIEWER of P;
 *   own OWNER of alpha, in no project; out in nothing; solo (OWN) MEMBER of P and G; admin (TENANT) in nothing.
 *
 * @return array{tenant: string, ws: string, p: array<string, string>, t: array<string, string>, people: array<string, array{user: string, tu: string, token: string}>}
 */
function tskWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant, 'alpha');
    $p = [
        'P' => Fx::project($tenant, $ws, 'P', 'ACTIVE'),
        'A' => Fx::project($tenant, $ws, 'A', 'ARCHIVED', 'COMPLETED'),
        'G' => Fx::project($tenant, $ws, 'G', 'ACTIVE'),
    ];

    $people = [];
    foreach (['mgr', 'mem', 'vie', 'own', 'out'] as $name) {
        $people[$name] = tskPerson($tenant, 'PARTICIPANT');
    }
    $people['solo'] = tskPerson($tenant, 'OWN');
    $people['admin'] = tskPerson($tenant, 'TENANT');
    Fx::workspaceMember($tenant, $ws, $people['own']['tu'], 'OWNER');
    foreach (['P', 'A', 'G'] as $code) {
        Fx::projectMember($tenant, $p[$code], $people['mgr']['tu'], 'MANAGER');
        Fx::projectMember($tenant, $p[$code], $people['mem']['tu'], 'MEMBER');
    }
    Fx::projectMember($tenant, $p['P'], $people['vie']['tu'], 'VIEWER');
    Fx::projectMember($tenant, $p['P'], $people['solo']['tu'], 'MEMBER');
    Fx::projectMember($tenant, $p['G'], $people['solo']['tu'], 'MEMBER');

    $t = [
        'P-1' => Fx::task($tenant, $p['P'], ['title' => 'Sign in with a passkey', 'created_by' => $people['mgr']['user']]),
        'P-2' => Fx::task($tenant, $p['P'], ['created_by' => $people['solo']['user']]),
        'P-3' => Fx::task($tenant, $p['P'], ['created_by' => $people['mgr']['user'], 'assignee_tenant_user_id' => $people['solo']['tu']]),
        'P-4' => Fx::task($tenant, $p['P'], ['title' => '100% done_ok', 'created_by' => $people['mem']['user']]),
        'A-1' => Fx::task($tenant, $p['A'], ['created_by' => $people['mem']['user']]),
        'G-1' => Fx::task($tenant, $p['G'], ['created_by' => $people['solo']['user']]),
    ];
    foreach (['P' => 5, 'A' => 2, 'G' => 2] as $code => $next) {
        Fx::db()->table('projects')->where('id', $p[$code])->update(['next_task_number' => $next]);
    }
    Fx::db()->table('projects')->where('id', $p['G'])->update(['deleted_at' => now()]);

    $other = Fx::tenant();
    $t['X-1'] = Fx::task($other, Fx::project($other, Fx::workspace($other), 'X'));

    return compact('tenant', 'ws', 'p', 't', 'people');
}

// --- Create ----------------------------------------------------------------------------------------------------

it('creates a TODO task with the next number and code of its project, the creator, the assignee and an audit entry', function () {
    $world = tskWorld();
    $mgr = $world['people']['mgr'];

    $response = tskCall($mgr['token'], $world['tenant'], 'POST', TSK_URI, [
        'project_id' => $world['p']['P'], 'title' => 'Ship it', 'description' => 'Soon', 'priority' => 'HIGH', 'due_date' => '2027-01-15',
        'assignee_id' => $world['people']['mem']['user'],
    ])->assertCreated();
    $id = (string) $response->json('data.id');

    expect(array_keys($response->json('data')))->toBe(['id', 'project_id', 'parent_task_id', 'number', 'code', 'title', 'description', 'status', 'sprint_id', 'column_id', 'position', 'board_version', 'priority', 'due_date', 'assignee_id', 'assignee_name', 'labels', 'created_by', 'created_at', 'updated_at', 'abilities'])
        ->and($response->json('data.number'))->toBe(5)
        ->and($response->json('data.code'))->toBe('P-5')
        ->and($response->json('data.status'))->toBe('TODO')
        ->and($response->json('data.priority'))->toBe('HIGH')
        ->and($response->json('data.due_date'))->toBe('2027-01-15')
        ->and($response->json('data.assignee_id'))->toBe($world['people']['mem']['user'])
        ->and($response->json('data.created_by'))->toBe($mgr['user'])
        ->and(Fx::db()->table('tasks')->where('id', $id)->value('assignee_tenant_user_id'))->toBe($world['people']['mem']['tu'])
        ->and(Fx::db()->table('projects')->where('id', $world['p']['P'])->value('next_task_number'))->toBe(6);

    $audit = Fx::db()->table('audit_logs')->where('action', 'task.created')->sole();
    expect($audit->resource_id)->toBe($id)
        ->and(json_decode($audit->new_values, true))->toEqual([
            'project_id' => $world['p']['P'], 'code' => 'P-5', 'title' => 'Ship it', 'description' => 'Soon', 'priority' => 'HIGH',
            'due_date' => '2027-01-15', 'assignee_id' => $world['people']['mem']['user'],
            'parent_task_id' => null, 'sprint_id' => null, 'sprint' => null, 'labels' => [],
        ]);

    $second = tskCall($mgr['token'], $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'Next'])->assertCreated();
    expect($second->json('data.code'))->toBe('P-6')
        ->and($second->json('data.priority'))->toBe('MEDIUM')
        ->and($second->json('data.assignee_id'))->toBeNull();
})->group('auth', 'tenant');

it('lets the MANAGER, a MEMBER and the OWNER of the workspace create, and refuses a VIEWER and someone outside', function (string $who, int $status) {
    $world = tskWorld();

    tskCall($world['people'][$who]['token'], $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'New'])->assertStatus($status);

    expect(Fx::db()->table('tasks')->where('title', 'New')->count())->toBe($status === 201 ? 1 : 0);
})->with([
    'MANAGER' => ['mgr', 201],
    'MEMBER' => ['mem', 201],
    'OWNER of the workspace' => ['own', 201],
    'TENANT, in nothing' => ['admin', 201],
    'OWN, MEMBER' => ['solo', 201],
    'VIEWER' => ['vie', 403],
    'not in it' => ['out', 403],
])->group('auth', 'scope', 'rbac');

it('refuses create without task.create', function () {
    $world = tskWorld();
    $person = tskPerson($world['tenant'], null, ['task.view' => 'TENANT']);

    tskCall($person['token'], $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'New'])->assertForbidden();
    expect(Fx::db()->table('tasks')->where('title', 'New')->count())->toBe(0);
})->group('auth', 'rbac');

it('answers 422 project_not_found for a missing, soft-deleted or foreign project, and 409 for an archived one', function () {
    $world = tskWorld();
    $admin = $world['people']['admin']['token'];
    $foreign = (string) Fx::db()->table('projects')->where('code', 'X')->value('id');

    foreach ([TSK_MISSING, $world['p']['G'], $foreign] as $project) {
        tskCall($admin, $world['tenant'], 'POST', TSK_URI, ['project_id' => $project, 'title' => 'New'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'project_not_found');
    }
    tskCall($admin, $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['A'], 'title' => 'New'])
        ->assertConflict()->assertJsonPath('error.code', 'project_archived');

    expect(Fx::db()->table('tasks')->where('title', 'New')->count())->toBe(0)
        ->and(Fx::db()->table('projects')->where('id', $world['p']['A'])->value('next_task_number'))->toBe(2);
})->group('auth', 'tenant');

it('refuses bad input with validation_failed, creating nothing', function (array $body, string $field) {
    $world = tskWorld();

    tskCall($world['people']['admin']['token'], $world['tenant'], 'POST', TSK_URI, [...['project_id' => $world['p']['P'], 'title' => 'New'], ...$body])
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => [$field]]]]);
    expect(Fx::db()->table('tasks')->where('project_id', $world['p']['P'])->count())->toBe(4);
})->with([
    'no title' => [['title' => ''], 'title'],
    'title too long' => [['title' => str_repeat('a', 256)], 'title'],
    'control character' => [['title' => "a\tb"], 'title'],
    'unknown priority' => [['priority' => 'SOMEDAY'], 'priority'],
    'due date with a time' => [['due_date' => '2027-01-15T10:00:00Z'], 'due_date'],
    'NUL in the description' => [['description' => "a\0b"], 'description'],
    'due date in the year 0' => [['due_date' => '0000-01-01'], 'due_date'],
    'assignee not a uuid' => [['assignee_id' => 'bob'], 'assignee_id'],
    'project not a uuid' => [['project_id' => 'P'], 'project_id'],
])->group('auth');

it('ignores the number, the code, the status, the creator and the tenant sent with a new task', function () {
    $world = tskWorld();
    $mem = $world['people']['mem'];

    $response = tskCall($mem['token'], $world['tenant'], 'POST', TSK_URI, [
        'project_id' => $world['p']['P'], 'title' => 'New', 'number' => 99, 'code' => 'HACK-1', 'status' => 'DONE',
        'created_by' => $world['people']['mgr']['user'], 'tenant_id' => Fx::tenant(), 'assignee_tenant_user_id' => $world['people']['vie']['tu'],
    ])->assertCreated();

    expect($response->json('data.code'))->toBe('P-5')
        ->and($response->json('data.status'))->toBe('TODO')
        ->and($response->json('data.created_by'))->toBe($mem['user'])
        ->and($response->json('data.assignee_id'))->toBeNull()
        ->and(Fx::db()->table('tasks')->where('id', $response->json('data.id'))->value('tenant_id'))->toBe($world['tenant']);
})->group('auth', 'sec');

// --- Assignee ---------------------------------------------------------------------------------------------------

it('gives a task only to an active MANAGER or MEMBER of its project, on create and on change', function (string $case, bool $allowed) {
    $world = tskWorld();
    $admin = $world['people']['admin']['token'];
    $assignee = match ($case) {
        'MANAGER' => $world['people']['mgr']['user'],
        'MEMBER' => $world['people']['mem']['user'],
        'VIEWER' => $world['people']['vie']['user'],
        'OWNER of the workspace, not in the project' => $world['people']['own']['user'],
        'not in the project' => $world['people']['out']['user'],
        'suspended MEMBER' => (function () use ($world): string {
            Fx::db()->table('tenant_users')->where('id', $world['people']['mem']['tu'])->update(['status' => 'SUSPENDED']);

            return $world['people']['mem']['user'];
        })(),
        'of another tenant' => (string) User::factory()->create()->id,
        default => TSK_MISSING,
    };

    $create = tskCall($admin, $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'New', 'assignee_id' => $assignee]);
    $change = tskCall($admin, $world['tenant'], 'PATCH', TSK_URI.'/'.$world['t']['P-1'], ['assignee_id' => $assignee]);

    if ($allowed) {
        $create->assertCreated()->assertJsonPath('data.assignee_id', $assignee);
        $change->assertOk()->assertJsonPath('data.assignee_id', $assignee);

        return;
    }
    $create->assertUnprocessable()->assertJsonPath('error.code', 'task_assignee_invalid');
    $change->assertUnprocessable()->assertJsonPath('error.code', 'task_assignee_invalid');
    expect(Fx::db()->table('tasks')->where('title', 'New')->count())->toBe(0)
        ->and(Fx::db()->table('tasks')->where('id', $world['t']['P-1'])->value('assignee_tenant_user_id'))->toBeNull();
})->with([
    'MANAGER' => ['MANAGER', true],
    'MEMBER' => ['MEMBER', true],
    'VIEWER' => ['VIEWER', false],
    'OWNER of the workspace, not in the project' => ['OWNER of the workspace, not in the project', false],
    'not in the project' => ['not in the project', false],
    'suspended MEMBER' => ['suspended MEMBER', false],
    'of another tenant' => ['of another tenant', false],
    'nobody' => ['nobody', false],
])->group('auth', 'tenant');

it('takes the assignee off with null, with the old and new user in the audit entry', function () {
    $world = tskWorld();
    $p3 = $world['t']['P-3'];

    tskCall($world['people']['mgr']['token'], $world['tenant'], 'PATCH', TSK_URI.'/'.$p3, ['assignee_id' => null])
        ->assertOk()->assertJsonPath('data.assignee_id', null);

    $audit = Fx::db()->table('audit_logs')->where('action', 'task.updated')->sole();
    expect(json_decode($audit->old_values, true))->toBe(['assignee_id' => $world['people']['solo']['user']])
        ->and(json_decode($audit->new_values, true))->toBe(['assignee_id' => null])
        ->and(Fx::db()->table('tasks')->where('id', $p3)->value('assignee_tenant_user_id'))->toBeNull();
})->group('auth');

it('writes nothing for the assignee it has, typed in capitals, and keeps the ids of a new one in lower case', function () {
    $world = tskWorld();
    $p3 = $world['t']['P-3'];
    $send = fn (string $user) => tskCall($world['people']['mgr']['token'], $world['tenant'], 'PATCH', TSK_URI.'/'.$p3, ['assignee_id' => strtoupper($user)])->assertOk();

    $send($world['people']['solo']['user'])->assertJsonPath('data.assignee_id', $world['people']['solo']['user']);

    expect(tskAudit($p3))->toBe([])
        ->and(Fx::db()->table('activities')->where('task_id', $p3)->count())->toBe(0);

    $send($world['people']['mem']['user'])->assertJsonPath('data.assignee_id', $world['people']['mem']['user']);

    expect(json_decode((string) Fx::db()->table('activities')->where('task_id', $p3)->sole()->new_values, true))->toBe(['assignee_id' => $world['people']['mem']['user']]);
})->group('auth');

// --- List, search and show -------------------------------------------------------------------------------------

it('lists the tasks each scope reaches, never those of a deleted project or another tenant', function (string $who, array $codes) {
    $world = tskWorld();

    expect(tskCodes(tskCall($world['people'][$who]['token'], $world['tenant'], 'GET', TSK_URI)))->toBe($codes);
})->with([
    'TENANT' => ['admin', ['A-1', 'P-1', 'P-2', 'P-3', 'P-4']],
    'PARTICIPANT, MEMBER of P and A' => ['mem', ['A-1', 'P-1', 'P-2', 'P-3', 'P-4']],
    'PARTICIPANT, VIEWER of P' => ['vie', ['P-1', 'P-2', 'P-3', 'P-4']],
    'PARTICIPANT, OWNER of the workspace' => ['own', ['A-1', 'P-1', 'P-2', 'P-3', 'P-4']],
    'PARTICIPANT, in nothing' => ['out', []],
    'OWN: made by or given to them' => ['solo', ['P-2', 'P-3']],
])->group('auth', 'scope', 'tenant');

it('searches the title and the code with filter[q], letter case ignored, % and _ as plain characters, within the scope', function (string $who, string $q, array $codes) {
    $world = tskWorld();

    expect(tskCodes(tskCall($world['people'][$who]['token'], $world['tenant'], 'GET', TSK_URI.'?filter[q]='.rawurlencode($q))))->toBe($codes);
})->with([
    'title' => ['admin', 'PASSKEY', ['P-1']],
    'code' => ['admin', 'p-3', ['P-3']],
    'percent sign' => ['admin', '%', ['P-4']],
    'underscore' => ['admin', '_', ['P-4']],
    'no match' => ['admin', 'nothing like it', []],
    'not beyond OWN' => ['solo', 'Task', ['P-2', 'P-3']],
    'not into a deleted project' => ['admin', 'G-1', []],
])->group('auth', 'scope');

it('filters by project, status, priority, assignee and creator, only ever narrowing, and refuses bad values', function () {
    $world = tskWorld();
    $admin = $world['people']['admin']['token'];
    Fx::db()->table('tasks')->where('id', $world['t']['P-2'])->update(['status' => 'DONE', 'column_id' => Fx::columnOf($world['p']['P'], 'DONE'), 'priority' => 'URGENT']);
    $get = fn (string $query) => tskCodes(tskCall($admin, $world['tenant'], 'GET', TSK_URI.'?'.$query));

    expect($get('filter[project_id]='.$world['p']['A']))->toBe(['A-1'])
        ->and($get('filter[status]=DONE'))->toBe(['P-2'])
        ->and($get('filter[priority]=URGENT'))->toBe(['P-2'])
        ->and($get('filter[assignee_id]='.$world['people']['solo']['user']))->toBe(['P-3'])
        ->and($get('filter[created_by]='.$world['people']['mem']['user']))->toBe(['A-1', 'P-4'])
        ->and($get('filter[project_id]='.$world['p']['G']))->toBe([]);

    $solo = $world['people']['solo']['token'];
    expect(tskCodes(tskCall($solo, $world['tenant'], 'GET', TSK_URI.'?filter[created_by]='.$world['people']['mem']['user'])))->toBe([]);

    foreach (['filter[status]=OPEN', 'filter[priority]=LOWEST', 'filter[project_id]=P', 'filter[assignee_id]=x', 'filter[q]='.str_repeat('a', 101), 'filter[title]=x', 'sort=priority'] as $bad) {
        tskCall($admin, $world['tenant'], 'GET', TSK_URI.'?'.$bad)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    }
})->group('auth', 'scope');

it('sorts by number, title and due date, newest first by default, and pages 20 at a time', function () {
    $world = tskWorld();
    $admin = $world['people']['admin']['token'];
    foreach (range(5, 24) as $n) {
        Fx::task($world['tenant'], $world['p']['P'], ['created_at' => Carbon::now()->addMinutes($n)]);
    }

    $first = tskCall($admin, $world['tenant'], 'GET', TSK_URI)->assertOk();
    expect(count((array) $first->json('data')))->toBe(20)
        ->and($first->json('meta.total'))->toBe(25)
        ->and($first->json('data.0.code'))->toBe('P-24');
    expect(tskCall($admin, $world['tenant'], 'GET', TSK_URI.'?filter[project_id]='.$world['p']['P'].'&sort=number&per_page=3')->json('data.*.code'))->toBe(['P-1', 'P-2', 'P-3']);
})->group('auth');

it('shows a task in scope, 403 outside it, and 404 for one missing, deleted, of a deleted project or another tenant, whatever the scope', function (string $who, string $inScope, string $outOfScope) {
    $world = tskWorld();
    $token = $world['people'][$who]['token'];
    $deleted = Fx::task($world['tenant'], $world['p']['P'], ['created_by' => $world['people']['solo']['user'], 'deleted_at' => now()]);

    tskCall($token, $world['tenant'], 'GET', TSK_URI.'/'.$world['t'][$inScope])->assertOk()->assertJsonPath('data.code', $inScope);
    if ($outOfScope !== '') {
        tskCall($token, $world['tenant'], 'GET', TSK_URI.'/'.$world['t'][$outOfScope])->assertForbidden();
    }
    foreach ([TSK_MISSING, $deleted, $world['t']['G-1'], $world['t']['X-1']] as $id) {
        tskCall($token, $world['tenant'], 'GET', TSK_URI.'/'.$id)->assertNotFound();
        tskCall($token, $world['tenant'], 'PATCH', TSK_URI.'/'.$id, ['title' => 'x'])->assertNotFound();
        tskCall($token, $world['tenant'], 'POST', TSK_URI.'/'.$id.'/status', ['status' => 'DONE'])->assertNotFound();
        tskCall($token, $world['tenant'], 'DELETE', TSK_URI.'/'.$id)->assertNotFound();
    }
    expect(Fx::db()->table('tasks')->where('id', $world['t']['G-1'])->value('title'))->toBe('Task 1');
})->with([
    'TENANT' => ['admin', 'P-1', ''],
    'PARTICIPANT' => ['vie', 'P-1', 'A-1'],
    'OWN' => ['solo', 'P-3', 'P-1'],
])->group('auth', 'scope', 'tenant');

// --- Change -----------------------------------------------------------------------------------------------------

it('changes the fields sent, with the old and new values in the audit entry, and writes nothing when nothing differs', function () {
    $world = tskWorld();
    $p1 = $world['t']['P-1'];
    $mem = $world['people']['mem']['token'];

    tskCall($mem, $world['tenant'], 'PATCH', TSK_URI.'/'.$p1, ['title' => 'Passkeys', 'priority' => 'URGENT', 'due_date' => '2027-02-01', 'description' => 'More'])
        ->assertOk()->assertJsonPath('data.title', 'Passkeys')->assertJsonPath('data.priority', 'URGENT')->assertJsonPath('data.due_date', '2027-02-01');

    $audit = Fx::db()->table('audit_logs')->where('action', 'task.updated')->sole();
    expect(json_decode($audit->old_values, true))->toEqual(['title' => 'Sign in with a passkey', 'description' => null, 'priority' => 'MEDIUM', 'due_date' => null])
        ->and(json_decode($audit->new_values, true))->toEqual(['title' => 'Passkeys', 'description' => 'More', 'priority' => 'URGENT', 'due_date' => '2027-02-01']);

    tskCall($mem, $world['tenant'], 'PATCH', TSK_URI.'/'.$p1, ['title' => 'Passkeys', 'due_date' => '2027-02-01'])->assertOk();
    tskCall($mem, $world['tenant'], 'PATCH', TSK_URI.'/'.$p1, ['due_date' => null, 'description' => null])->assertOk()->assertJsonPath('data.due_date', null);
    expect(tskAudit($p1))->toBe(['task.updated', 'task.updated']);
})->group('auth');

it('never changes the project, the parent, the code or the status through PATCH, and wants at least one field', function (array $body, string $field) {
    $world = tskWorld();

    tskCall($world['people']['admin']['token'], $world['tenant'], 'PATCH', TSK_URI.'/'.$world['t']['P-1'], $body)
        ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['fields' => [$field]]]]);
    expect(tskAudit($world['t']['P-1']))->toBe([]);
})->with([
    'project' => [['project_id' => TSK_MISSING], 'project_id'],
    'code' => [['code' => 'P-99'], 'code'],
    'parent' => [['parent_task_id' => TSK_MISSING], 'parent_task_id'],
    'status' => [['status' => 'DONE'], 'status'],
    'nothing' => [[], 'title'],
    'empty title' => [['title' => ''], 'title'],
    'NUL in the description' => [['description' => "a\0b"], 'description'],
    'due date in the year 0' => [['due_date' => '0000-01-01'], 'due_date'],
])->group('auth');

it('lets the MANAGER, any MEMBER and the OWNER of the workspace change any task, and refuses a VIEWER and OWN beyond its tasks', function (string $who, string $task, int $status) {
    $world = tskWorld();
    $token = $world['people'][$who]['token'];

    tskCall($token, $world['tenant'], 'PATCH', TSK_URI.'/'.$world['t'][$task], ['title' => 'Changed'])->assertStatus($status);
    tskCall($token, $world['tenant'], 'POST', TSK_URI.'/'.$world['t'][$task].'/status', ['status' => 'IN_PROGRESS'])->assertStatus($status);

    expect(Fx::db()->table('tasks')->where('id', $world['t'][$task])->value('title') === 'Changed')->toBe($status === 200);
})->with([
    'MANAGER' => ['mgr', 'P-4', 200],
    'MEMBER, made by someone else' => ['mem', 'P-1', 200],
    'OWNER of the workspace' => ['own', 'P-1', 200],
    'TENANT' => ['admin', 'P-1', 200],
    'OWN, given to them' => ['solo', 'P-3', 200],
    'OWN, made by them' => ['solo', 'P-2', 200],
    'VIEWER' => ['vie', 'P-1', 403],
    'OWN, not theirs' => ['solo', 'P-1', 403],
    'in nothing' => ['out', 'P-1', 403],
])->group('auth', 'scope', 'rbac');

it('leaves someone with OWN who became a VIEWER of the project only looking at the task given to them', function () {
    $world = tskWorld();
    $solo = $world['people']['solo'];
    Fx::db()->table('project_members')->where('project_id', $world['p']['P'])->where('tenant_user_id', $solo['tu'])->update(['role' => 'VIEWER']);

    tskCall($solo['token'], $world['tenant'], 'GET', TSK_URI.'/'.$world['t']['P-3'])->assertOk();
    tskCall($solo['token'], $world['tenant'], 'PATCH', TSK_URI.'/'.$world['t']['P-3'], ['title' => 'x'])->assertForbidden();
    tskCall($solo['token'], $world['tenant'], 'DELETE', TSK_URI.'/'.$world['t']['P-2'])->assertForbidden();
})->group('auth', 'scope', 'rbac');

it('moves the status freely with an audit entry, writes nothing for the same status, and refuses an unknown one', function () {
    $world = tskWorld();
    $p1 = $world['t']['P-1'];
    $mem = $world['people']['mem']['token'];

    foreach (['DONE', 'TODO', 'CANCELLED', 'IN_REVIEW'] as $status) {
        tskCall($mem, $world['tenant'], 'POST', TSK_URI.'/'.$p1.'/status', ['status' => $status])->assertOk()->assertJsonPath('data.status', $status);
    }
    tskCall($mem, $world['tenant'], 'POST', TSK_URI.'/'.$p1.'/status', ['status' => 'IN_REVIEW'])->assertOk();
    tskCall($mem, $world['tenant'], 'POST', TSK_URI.'/'.$p1.'/status', ['status' => 'OPEN'])->assertUnprocessable();

    $last = Fx::db()->table('audit_logs')->where('resource_id', $p1)->orderByDesc('created_at')->first();
    expect(tskAudit($p1))->toBe(array_fill(0, 4, 'task.status_changed'))
        ->and(json_decode((string) $last?->old_values, true))->toBe(['status' => 'CANCELLED'])
        ->and(json_decode((string) $last?->new_values, true))->toBe(['status' => 'IN_REVIEW']);
})->group('auth');

it('keeps the tasks of an archived project read-only: they are listed and shown, not changed, moved or deleted', function () {
    $world = tskWorld();
    $a1 = $world['t']['A-1'];
    $mgr = $world['people']['mgr']['token'];

    tskCall($mgr, $world['tenant'], 'GET', TSK_URI.'/'.$a1)->assertOk();
    tskCall($mgr, $world['tenant'], 'PATCH', TSK_URI.'/'.$a1, ['title' => 'x'])->assertConflict()->assertJsonPath('error.code', 'project_archived');
    tskCall($mgr, $world['tenant'], 'PATCH', TSK_URI.'/'.$a1, ['assignee_id' => $world['people']['mem']['user']])->assertConflict();
    tskCall($mgr, $world['tenant'], 'POST', TSK_URI.'/'.$a1.'/status', ['status' => 'DONE'])->assertConflict()->assertJsonPath('error.code', 'project_archived');
    tskCall($mgr, $world['tenant'], 'DELETE', TSK_URI.'/'.$a1)->assertConflict()->assertJsonPath('error.code', 'project_archived');

    $row = Fx::db()->table('tasks')->where('id', $a1)->sole();
    expect($row->title)->toBe('Task 1')->and($row->status)->toBe('TODO')->and($row->deleted_at)->toBeNull()->and(tskAudit($a1))->toBe([]);
})->group('auth');

// --- Delete -----------------------------------------------------------------------------------------------------

it('lets the MANAGER and the OWNER of the workspace delete any task, a MEMBER only the ones they made, a VIEWER none', function (string $who, string $task, int $status) {
    $world = tskWorld();

    tskCall($world['people'][$who]['token'], $world['tenant'], 'DELETE', TSK_URI.'/'.$world['t'][$task])->assertStatus($status);

    expect(Fx::db()->table('tasks')->where('id', $world['t'][$task])->value('deleted_at') !== null)->toBe($status === 204);
})->with([
    'MANAGER' => ['mgr', 'P-4', 204],
    'OWNER of the workspace' => ['own', 'P-4', 204],
    'TENANT' => ['admin', 'P-1', 204],
    'MEMBER, made by them' => ['mem', 'P-4', 204],
    'MEMBER, made by someone else' => ['mem', 'P-1', 403],
    'OWN, MEMBER, made by them' => ['solo', 'P-2', 204],
    'OWN, MEMBER, only given to them' => ['solo', 'P-3', 403],
    'VIEWER' => ['vie', 'P-1', 403],
])->group('auth', 'scope', 'rbac');

it('soft-deletes a task with an audit entry, never gives its number again, and refuses while it has live subtasks', function () {
    $world = tskWorld();
    $admin = $world['people']['admin']['token'];
    $p1 = $world['t']['P-1'];
    $child = Fx::task($world['tenant'], $world['p']['P'], ['number' => 50, 'parent_task_id' => $p1]);

    tskCall($admin, $world['tenant'], 'DELETE', TSK_URI.'/'.$p1)->assertConflict()->assertJsonPath('error.code', 'task_has_subtasks');
    Fx::db()->table('tasks')->where('id', $child)->update(['deleted_at' => now()]);
    tskCall($admin, $world['tenant'], 'DELETE', TSK_URI.'/'.$world['t']['P-4'])->assertNoContent();
    tskCall($admin, $world['tenant'], 'DELETE', TSK_URI.'/'.$p1)->assertNoContent();

    // What the task was is kept with the entry: its row is no longer shown by the API.
    $entry = Fx::db()->table('audit_logs')->where('action', 'task.deleted')->where('resource_id', $p1)->sole();
    expect($entry->new_values)->toBeNull()
        ->and(json_decode((string) $entry->old_values, true))->toEqual(['project_id' => $world['p']['P'], 'code' => 'P-1', 'title' => Fx::db()->table('tasks')->where('id', $p1)->value('title'), 'status' => 'TODO']);

    expect(tskAudit($p1))->toBe(['task.deleted'])
        ->and(tskCodes(tskCall($admin, $world['tenant'], 'GET', TSK_URI.'?filter[project_id]='.$world['p']['P'])))->toBe(['P-2', 'P-3']);
    tskCall($admin, $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'New'])->assertJsonPath('data.code', 'P-5');
})->group('auth');

// --- Subtasks (step 3.4) ----------------------------------------------------------------------------------------

it('makes a subtask under a task of the same project, and lists the subtasks of a task', function () {
    $world = tskWorld();
    $mem = $world['people']['mem']['token'];
    $p1 = $world['t']['P-1'];

    $response = tskCall($mem, $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'Part', 'parent_task_id' => $p1])
        ->assertCreated()->assertJsonPath('data.parent_task_id', $p1)->assertJsonPath('data.code', 'P-5');

    $entry = Fx::db()->table('audit_logs')->where('resource_id', $response->json('data.id'))->value('new_values');
    expect(json_decode((string) $entry, true)['parent_task_id'])->toBe($p1)
        ->and(tskCodes(tskCall($mem, $world['tenant'], 'GET', TSK_URI.'?filter[parent_task_id]='.$p1)))->toBe(['P-5'])
        // The filter only narrows: solo (OWN) sees neither the parent nor the subtask.
        ->and(tskCodes(tskCall($world['people']['solo']['token'], $world['tenant'], 'GET', TSK_URI.'?filter[parent_task_id]='.$p1)))->toBe([]);
    tskCall($mem, $world['tenant'], 'GET', TSK_URI.'?filter[parent_task_id]=x')->assertStatus(422);
})->group('auth', 'scope');

it('answers 422 task_parent_invalid to a parent that cannot be, creating nothing', function (string $case) {
    $world = tskWorld();
    $subtask = Fx::task($world['tenant'], $world['p']['P'], ['number' => 50, 'parent_task_id' => $world['t']['P-1']]);
    $deleted = Fx::task($world['tenant'], $world['p']['P'], ['number' => 51, 'deleted_at' => now()]);
    [$who, $parent] = [
        'missing' => ['admin', TSK_MISSING],
        'a subtask' => ['admin', $subtask],
        'deleted' => ['admin', $deleted],
        'of another project' => ['admin', $world['t']['A-1']],
        'of another tenant' => ['admin', $world['t']['X-1']],
        'out of sight (OWN)' => ['solo', $world['t']['P-1']],
    ][$case];
    $before = Fx::db()->table('tasks')->count();

    tskCall($world['people'][$who]['token'], $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'Part', 'parent_task_id' => $parent])
        ->assertStatus(422)->assertJsonPath('error.code', 'task_parent_invalid');

    expect(Fx::db()->table('tasks')->count())->toBe($before)
        ->and(Fx::db()->table('projects')->where('id', $world['p']['P'])->value('next_task_number'))->toBe(5);
})->with(['missing', 'a subtask', 'deleted', 'of another project', 'of another tenant', 'out of sight (OWN)'])->group('auth', 'scope', 'tenant');

it('lets someone with OWN make a subtask under a task given to them', function () {
    $world = tskWorld();

    tskCall($world['people']['solo']['token'], $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'Part', 'parent_task_id' => $world['t']['P-3']])
        ->assertCreated()->assertJsonPath('data.parent_task_id', $world['t']['P-3']);
})->group('auth', 'scope');

// --- Labels of a task (step 3.4) --------------------------------------------------------------------------------

it('gives a task labels of its project as a whole set, by name, with their names in the audit entry', function () {
    $world = tskWorld();
    $mem = $world['people']['mem']['token'];
    [$bug, $api, $ui] = array_map(fn ($name) => Fx::projectLabel($world['tenant'], $world['p']['P'], $name), ['bug', 'api', 'ui']);
    $names = fn (TestResponse $response): array => array_column((array) $response->json('data.labels'), 'name');

    $created = tskCall($mem, $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'New', 'label_ids' => [$bug, $api]])->assertCreated();
    expect($created->json('data.labels'))->toBe([['id' => $api, 'name' => 'api', 'color' => '#D93F0B'], ['id' => $bug, 'name' => 'bug', 'color' => '#D93F0B']]);
    $id = (string) $created->json('data.id');
    $uri = TSK_URI.'/'.$id;

    // The same set in another order writes nothing.
    tskCall($mem, $world['tenant'], 'PATCH', $uri, ['label_ids' => [$bug, $api]])->assertOk();
    expect(tskAudit($id))->toBe(['task.created']);

    Fx::db()->table('tasks')->where('id', $id)->update(['updated_at' => '2026-01-01 00:00:00+00']);
    $changed = tskCall($mem, $world['tenant'], 'PATCH', $uri, ['label_ids' => [$ui, $bug]])->assertOk();
    expect($names($changed))->toBe(['bug', 'ui'])
        ->and($changed->json('data.updated_at'))->not->toStartWith('2026-01-01');
    $entry = Fx::db()->table('audit_logs')->where('resource_id', $id)->where('action', 'task.updated')->sole();
    expect(json_decode($entry->old_values, true))->toBe(['labels' => ['api', 'bug']])
        ->and(json_decode($entry->new_values, true))->toBe(['labels' => ['bug', 'ui']]);

    // Another field alone leaves the labels; an empty list takes them all off.
    expect($names(tskCall($mem, $world['tenant'], 'PATCH', $uri, ['title' => 'Other'])->assertOk()))->toBe(['bug', 'ui'])
        ->and($names(tskCall($mem, $world['tenant'], 'PATCH', $uri, ['label_ids' => []])->assertOk()))->toBe([])
        ->and(Fx::db()->table('task_labels')->where('task_id', $id)->count())->toBe(0);
})->group('auth');

it('refuses labels that are not of the project, changing nothing', function (string $case) {
    $world = tskWorld();
    $admin = $world['people']['admin']['token'];
    $own = Fx::projectLabel($world['tenant'], $world['p']['P'], 'bug');
    Fx::taskLabel($world['tenant'], $world['p']['P'], $world['t']['P-1'], $own);
    $foreign = Fx::tenant();
    $label = match ($case) {
        'missing' => TSK_MISSING,
        'of another project' => Fx::projectLabel($world['tenant'], $world['p']['A'], 'api'),
        default => Fx::projectLabel($foreign, Fx::project($foreign, Fx::workspace($foreign), 'F'), 'api'),
    };

    tskCall($admin, $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'New', 'label_ids' => [$own, $label]])->assertStatus(422)->assertJsonPath('error.code', 'task_label_invalid');
    tskCall($admin, $world['tenant'], 'PATCH', TSK_URI.'/'.$world['t']['P-1'], ['title' => 'Other', 'label_ids' => [$label]])->assertStatus(422)->assertJsonPath('error.code', 'task_label_invalid');

    expect(Fx::db()->table('task_labels')->where('task_id', $world['t']['P-1'])->pluck('label_id')->all())->toBe([$own])
        ->and(Fx::db()->table('tasks')->where('id', $world['t']['P-1'])->value('title'))->toBe('Sign in with a passkey')
        ->and(Fx::db()->table('tasks')->where('project_id', $world['p']['P'])->count())->toBe(4);
})->with(['missing', 'of another project', 'of another tenant'])->group('auth', 'tenant');

it('refuses label_ids that is null, no list, repeated or longer than 20', function (mixed $ids) {
    $world = tskWorld();

    tskCall($world['people']['admin']['token'], $world['tenant'], 'PATCH', TSK_URI.'/'.$world['t']['P-1'], ['label_ids' => $ids])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->with([
    'null' => [null],
    'one id' => [TSK_MISSING],
    'an object' => [['a' => TSK_MISSING]],
    'not an id' => [['x']],
    'the same id twice, in another letter case' => [[TSK_MISSING, strtoupper(TSK_MISSING)]],
    '21 ids' => [array_map(fn (int $i) => sprintf('0198a1c2-0000-7000-8000-%012d', $i), range(1, 21))],
])->group('auth');

it('filters the tasks by label, only ever narrowing', function () {
    $world = tskWorld();
    $bug = Fx::projectLabel($world['tenant'], $world['p']['P'], 'bug');
    foreach (['P-1', 'P-3'] as $code) {
        Fx::taskLabel($world['tenant'], $world['p']['P'], $world['t'][$code], $bug);
    }
    $codes = fn (string $who, string $query) => tskCodes(tskCall($world['people'][$who]['token'], $world['tenant'], 'GET', TSK_URI.'?filter[label_id]='.$query));

    expect($codes('admin', $bug))->toBe(['P-1', 'P-3'])
        ->and($codes('solo', $bug))->toBe(['P-3'])
        ->and($codes('out', $bug))->toBe([])
        ->and($codes('admin', $bug.'&filter[q]=passkey'))->toBe(['P-1'])
        ->and($codes('admin', TSK_MISSING))->toBe([]);
    tskCall($world['people']['admin']['token'], $world['tenant'], 'GET', TSK_URI.'?filter[label_id]=bug')->assertStatus(422);
})->group('auth', 'scope');

// --- Leaving the project or the workspace takes a person off their tasks (step 3.4) -------------------------------

/**
 * @param  array<string, string>  $tasks
 * @return array<string, string|null> the assignee (tenant_users id) of each task
 */
function tskAssignees(array $tasks): array
{
    return array_map(fn (string $id) => Fx::db()->table('tasks')->where('id', $id)->value('assignee_tenant_user_id'), $tasks);
}

it('takes someone who leaves a project off its live tasks, with an audit entry each, and off nothing else', function () {
    $world = tskWorld();
    ['tu' => $solo, 'user' => $user] = $world['people']['solo'];
    $mem = $world['people']['mem']['tu'];
    $boss = tskPerson($world['tenant'], null, ['project.manage_members' => 'TENANT'])['token'];
    $tasks = [
        'todo' => $world['t']['P-3'],
        'done' => Fx::task($world['tenant'], $world['p']['P'], ['status' => 'DONE', 'assignee_tenant_user_id' => $solo]),
        'deleted' => Fx::task($world['tenant'], $world['p']['P'], ['assignee_tenant_user_id' => $solo, 'deleted_at' => now()]),
        'of someone else' => Fx::task($world['tenant'], $world['p']['P'], ['assignee_tenant_user_id' => $mem]),
        'elsewhere' => Fx::task($world['tenant'], $world['p']['A'], ['assignee_tenant_user_id' => $solo]),
    ];

    tskCall($boss, $world['tenant'], 'DELETE', '/api/v1/projects/'.$world['p']['P']."/members/{$user}")->assertNoContent();

    expect(tskAssignees($tasks))->toBe(['todo' => null, 'done' => null, 'deleted' => $solo, 'of someone else' => $mem, 'elsewhere' => $solo]);
    $entries = Fx::db()->table('audit_logs')->where('action', 'task.updated')->get();
    expect($entries->pluck('resource_id')->sort()->values()->all())->toBe(collect([$tasks['todo'], $tasks['done']])->sort()->values()->all());
    foreach ($entries as $entry) {
        expect(json_decode($entry->old_values, true))->toBe(['assignee_id' => $user])
            ->and(json_decode($entry->new_values, true))->toEqual(['assignee_id' => null, 'reason' => 'removed_from_project']);
    }
})->group('auth');

it('takes someone who leaves a workspace off the tasks of all its projects, archived and deleted ones too, not of another workspace', function () {
    $world = tskWorld();
    ['tu' => $solo, 'user' => $user] = $world['people']['solo'];
    Fx::workspaceMember($world['tenant'], $world['ws'], $solo, 'MEMBER');
    Fx::projectMember($world['tenant'], $world['p']['A'], $solo, 'MEMBER');
    $beta = Fx::project($world['tenant'], Fx::workspace($world['tenant'], 'beta'), 'B', 'ACTIVE');
    Fx::projectMember($world['tenant'], $beta, $solo, 'MEMBER');
    $given = ['assignee_tenant_user_id' => $solo];
    $tasks = [
        'P' => $world['t']['P-3'],
        'A' => Fx::task($world['tenant'], $world['p']['A'], $given),
        'G' => Fx::task($world['tenant'], $world['p']['G'], $given),
        'B' => Fx::task($world['tenant'], $beta, $given),
    ];
    $boss = tskPerson($world['tenant'], null, ['project_workspace.manage_members' => 'TENANT'])['token'];
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = strtolower($query->sql);
    });

    tskCall($boss, $world['tenant'], 'DELETE', '/api/v1/project-workspaces/'.$world['ws']."/members/{$user}")->assertNoContent();

    expect(tskAssignees($tasks))->toBe(['P' => null, 'A' => null, 'G' => null, 'B' => $solo]);
    $reasons = Fx::db()->table('audit_logs')->where('action', 'task.updated')->pluck('new_values')->map(fn ($json) => json_decode($json, true)['reason'])->all();
    expect($reasons)->toBe(array_fill(0, 3, 'removed_from_workspace'));

    // Locks: the workspace, then the projects, then the tasks.
    $lock = function (string $table) use (&$log): ?int {
        return array_key_first(array_filter($log, fn ($sql) => str_contains($sql, "from \"{$table}\"") && str_ends_with($sql, 'for update')));
    };
    expect($lock('workspaces'))->not->toBeNull()->and($lock('projects'))->not->toBeNull()->and($lock('tasks'))->not->toBeNull()
        ->and((int) $lock('workspaces') < (int) $lock('projects'))->toBeTrue()
        ->and((int) $lock('projects') < (int) $lock('tasks'))->toBeTrue();
})->group('auth');

// --- Locks, queries and plans -----------------------------------------------------------------------------------

it('locks the project for update before it numbers a task, for update before it moves a task, and for share before it changes one', function () {
    $world = tskWorld();
    $admin = $world['people']['admin']['token'];
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = strtolower($query->sql);
    });
    // A plain closure: an arrow function would hold the log as it was when it was made (empty).
    $first = function (string ...$needles) use (&$log): ?int {
        return array_key_first(array_filter($log, fn ($sql) => array_reduce($needles, fn ($all, $n) => $all && str_contains($sql, $n), true)));
    };

    tskCall($admin, $world['tenant'], 'POST', TSK_URI, ['project_id' => $world['p']['P'], 'title' => 'New'])->assertCreated();
    $lock = $first('from "projects"', 'for update');
    $insert = $first('insert into "tasks"');
    expect($lock)->not->toBeNull()->and($insert)->not->toBeNull()->and((int) $lock < (int) $insert)->toBeTrue();

    $log = [];
    tskCall($admin, $world['tenant'], 'POST', TSK_URI.'/'.$world['t']['P-1'].'/status', ['status' => 'DONE'])->assertOk();
    $project = $first('from "projects"', 'for update');
    $task = $first('from "tasks"', 'for update');
    // Reading the end of the column comes after both locks, or two cards could be given the same place.
    $end = $first('select max("position")');
    $update = $first('update "tasks"');
    expect($project)->not->toBeNull()->and($task)->not->toBeNull()->and($end)->not->toBeNull()->and($update)->not->toBeNull()
        ->and((int) $project < (int) $task)->toBeTrue()
        ->and((int) $task < (int) $end)->toBeTrue()
        ->and((int) $end < (int) $update)->toBeTrue();

    $log = [];
    tskCall($admin, $world['tenant'], 'PATCH', TSK_URI.'/'.$world['t']['P-1'], ['title' => 'Other'])->assertOk();
    $project = $first('from "projects"', 'for share');
    $task = $first('from "tasks"', 'for update');
    $update = $first('update "tasks"');
    expect($project)->not->toBeNull()->and($task)->not->toBeNull()->and($update)->not->toBeNull()
        ->and((int) $project < (int) $task)->toBeTrue()
        ->and((int) $task < (int) $update)->toBeTrue()
        ->and($first('from "projects"', 'for update'))->toBeNull();
})->group('auth');

it('reads the task list with a constant number of queries', function (string $scope) {
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    $tenant = Fx::tenant();
    $caller = tskPerson($tenant, $scope);
    $ws = Fx::workspace($tenant, 'WS');
    $project = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    Fx::projectMember($tenant, $project, $caller['tu'], 'MEMBER');
    $label = Fx::projectLabel($tenant, $project);
    Fx::taskLabel($tenant, $project, Fx::task($tenant, $project, ['created_by' => $caller['user'], 'assignee_tenant_user_id' => $caller['tu']]), $label);
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        // PARTICIPANT and OWN narrow by the list of the caller's projects: one placeholder each, still one statement.
        $log[] = preg_replace('/\(\?(, \?)*\)/', '(?...)', $query->sql);
    });
    $queries = function () use ($caller, $tenant, &$log): array {
        $before = count($log);
        tskCall($caller['token'], $tenant, 'GET', TSK_URI.'?per_page=100&filter[q]=task')->assertOk();

        return array_slice($log, $before);
    };

    $queries(); // warms what is cached for the person
    $few = $queries();
    foreach (range(1, 30) as $i) {
        $other = Fx::membership($tenant, (string) User::factory()->create()->id);
        Fx::projectMember($tenant, $project, $other, 'MEMBER');
        $task = Fx::task($tenant, $project, ['created_by' => $caller['user'], 'assignee_tenant_user_id' => $i % 2 === 0 ? $other : $caller['tu']]);
        Fx::taskLabel($tenant, $project, $task, $label);
    }
    $many = $queries();
    Carbon::setTestNow();

    expect($many)->toBe($few)
        ->and(tskCall($caller['token'], $tenant, 'GET', TSK_URI.'?per_page=100')->json('meta.total'))->toBe(31);
})->with(['TENANT', 'PARTICIPANT', 'OWN'])->group('auth', 'scope');

it('reads tasks through an index with PARTICIPANT and OWN, search or not, as the application role under RLS', function (string $who, string $query) {
    $world = tskWorld();
    $log = [];
    DB::listen(function (QueryExecuted $executed) use (&$log) {
        if (str_contains($executed->sql, 'from "tasks"') && str_contains($executed->sql, 'limit')) {
            $log[] = [$executed->sql, $executed->bindings];
        }
    });
    tskCall($world['people'][$who]['token'], $world['tenant'], 'GET', TSK_URI.$query)->assertOk();
    expect($log)->toHaveCount(1);
    [$sql, $bindings] = $log[0];

    // The statement the list ran, planned again on the application connection with the tenant set, as the request does.
    // A few rows would send the planner to a sequential scan whatever indexes exist: ask for the index plan. Under RLS
    // only leakproof conditions reach an index: the project and the people are uuid equalities, which are; ILIKE is not
    // (backlog), so the search itself is never asked to use one.
    $plan = Fx::asTenant($world['tenant'], function ($db) use ($sql, $bindings): string {
        $db->statement('set local enable_seqscan = off');

        return implode("\n", array_map(fn ($row) => (string) ((array) $row)['QUERY PLAN'], $db->select('explain '.$sql, $bindings)));
    });

    expect($plan)->not->toContain('Seq Scan on tasks')
        ->and($plan)->toMatch('/Index (Only )?Scan using idx_tasks_\w+ on tasks|Bitmap Index Scan on (idx|uq)_tasks_\w+/');
})->with([
    'PARTICIPANT' => ['mem', ''],
    'PARTICIPANT, filter[q]' => ['mem', '?filter[q]=passkey'],
    'OWN' => ['solo', ''],
    'OWN, filter[q]' => ['solo', '?filter[q]=task'],
])->group('auth', 'db');
