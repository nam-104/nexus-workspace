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

// Task P3-12, step 12.1: what the task list and the board need of the API: what the caller may do with a task, held against
// the endpoints themselves so the two can never say different things, the name of the assignee, and GET /projects/{project}/board.

const TS_TASKS = '/api/v1/tasks';

const TS_ALL = ['project.view', 'task.view', 'task.create', 'task.update', 'task.delete'];

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function tsCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * @param  array<string, string>  $grants
 * @return array{user: string, tu: string, token: string}
 */
function tsPerson(string $tenant, array $grants): array
{
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');

    return ['user' => (string) $user->id, 'tu' => $tu, 'token' => ScopeFixtures::token($user)];
}

/** @return array{user: string, tu: string} someone in the project, who does not sign in */
function tsNamed(string $tenant, string $project, string $name, string $status = 'ACTIVE'): array
{
    $user = (string) User::factory()->create(['full_name' => $name, 'email' => strtolower($name).'@secret.test'])->id;
    $tu = Fx::membership($tenant, $user, $status);
    Fx::projectMember($tenant, $project, $tu, 'MEMBER');

    return ['user' => $user, 'tu' => $tu];
}

/** @return array{array<string, string>, string|null, string|null} grants, role in the workspace, role in the project */
function tsKind(string $who): array
{
    $all = fn (string $scope) => array_fill_keys(TS_ALL, $scope);
    $view = ['project.view' => 'TENANT', 'task.view' => 'TENANT'];

    return match ($who) {
        'admin' => [$all('TENANT'), null, null],
        'views everything' => [$view, 'OWNER', 'MANAGER'],
        'workspace owner' => [$all('PARTICIPANT'), 'OWNER', null],
        'manager' => [$all('PARTICIPANT'), 'MEMBER', 'MANAGER'],
        'member' => [$all('PARTICIPANT'), 'MEMBER', 'MEMBER'],
        'viewer' => [$all('PARTICIPANT'), 'MEMBER', 'VIEWER'],
        'own only, member' => [[...$all('OWN'), ...$view], 'MEMBER', 'MEMBER'],
        'own only, viewer' => [[...$all('OWN'), ...$view], 'MEMBER', 'VIEWER'],
        'sees all, in nothing' => [[...$all('PARTICIPANT'), ...$view], null, null],
        'may only update' => [[...$view, 'task.update' => 'PARTICIPANT'], null, 'MANAGER'],
        'may only delete' => [[...$view, 'task.delete' => 'PARTICIPANT'], null, 'MANAGER'],
        default => throw new LogicException($who),
    };
}

/**
 * Project P with three tasks: one the caller made, one given to them, one of somebody else; and project Q, where the
 * caller's role is another one, with a task of somebody else.
 *
 * @return array{tenant: string, caller: array{user: string, tu: string, token: string}, p: string, q: string, t: array<string, string>}
 */
function tsWorld(string $who, bool $archived = false): array
{
    $tenant = Fx::tenant();
    [$grants, $wsRole, $role] = tsKind($who);
    $caller = tsPerson($tenant, $grants);
    $ws = Fx::workspace($tenant, 'MOBILE');
    $p = $archived ? Fx::project($tenant, $ws, 'P', 'ARCHIVED', 'ACTIVE') : Fx::project($tenant, $ws, 'P', 'ACTIVE');
    $q = Fx::project($tenant, Fx::workspace($tenant, 'OTHER'), 'Q', 'ACTIVE');
    if ($wsRole !== null) {
        Fx::workspaceMember($tenant, $ws, $caller['tu'], $wsRole);
    }
    if ($role !== null) {
        Fx::projectMember($tenant, $p, $caller['tu'], $role);
        Fx::projectMember($tenant, $q, $caller['tu'], $role === 'VIEWER' ? 'MANAGER' : 'VIEWER');
    }
    // Somebody else leads the project: their role is not taken for the caller's.
    $lead = tsNamed($tenant, $q, 'Lead');
    Fx::projectMember($tenant, $p, $lead['tu'], 'MANAGER');
    $t = [
        'made' => Fx::task($tenant, $p, ['created_by' => $caller['user']]),
        'given' => Fx::task($tenant, $p, ['created_by' => $lead['user'], 'assignee_tenant_user_id' => $caller['tu']]),
        'other' => Fx::task($tenant, $p, ['created_by' => $lead['user']]),
        'q' => Fx::task($tenant, $q, ['created_by' => $lead['user']]),
    ];
    foreach ([$p, $q] as $project) {
        Fx::db()->table('projects')->where('id', $project)->update(['next_task_number' => 10]);
    }

    return compact('tenant', 'caller', 'p', 'q', 't');
}

// --- Abilities and names ----------------------------------------------------------------------------------------

it('says of a task exactly what its endpoints then allow, in the list, on the board and on its own', function (string $who, bool $archived, array $expected) {
    ['tenant' => $tenant, 'caller' => $caller, 'p' => $p, 't' => $t] = tsWorld($who, $archived);
    $call = fn (string $method, string $uri, array $body = []) => tsCall($caller['token'], $tenant, $method, $uri, $body);

    $rows = array_column((array) $call('GET', TS_TASKS)->assertOk()->json('data'), 'abilities', 'id');
    $cards = array_column(array_merge(...array_column((array) $call('GET', "/api/v1/projects/{$p}/board")->assertOk()->json('data.columns'), 'tasks')), 'abilities', 'id');
    $told = [];
    foreach (array_keys($expected) as $name) {
        $told[$name] = $call('GET', TS_TASKS.'/'.$t[$name])->assertOk()->json('data.abilities');
        expect($rows[$t[$name]])->toBe($told[$name]);
        if ($name !== 'q') {
            expect($cards[$t[$name]])->toBe($told[$name]);
        }
    }

    expect($told)->toBe(array_map(fn (array $pair) => array_combine(['update', 'delete'], $pair), $expected));
    foreach ($told as $name => $abilities) {
        $row = Fx::db()->table('tasks')->where('id', $t[$name])->sole();
        // Allowed is a success: the tasks of an archived project answer 409.
        expect([
            $call('PATCH', TS_TASKS.'/'.$t[$name], ['title' => 'Renamed'])->isSuccessful(),
            $call('POST', TS_TASKS.'/'.$t[$name].'/move', ['column_id' => $row->column_id, 'after_task_id' => null, 'board_version' => $row->board_version])->isSuccessful(),
            $call('DELETE', TS_TASKS.'/'.$t[$name])->isSuccessful(),
        ])->toBe([$abilities['update'], $abilities['update'], $abilities['delete']], "{$who}: {$name}");
    }
})->with([
    ['admin', false, ['made' => [true, true], 'other' => [true, true], 'q' => [true, true]]],
    ['admin', true, ['made' => [false, false], 'other' => [false, false], 'q' => [true, true]]],
    ['views everything', false, ['made' => [false, false], 'given' => [false, false], 'other' => [false, false]]],
    ['workspace owner', false, ['made' => [true, true], 'other' => [true, true]]],
    ['workspace owner', true, ['made' => [false, false], 'other' => [false, false]]],
    ['manager', false, ['made' => [true, true], 'other' => [true, true], 'q' => [false, false]]],
    ['member', false, ['made' => [true, true], 'given' => [true, false], 'other' => [true, false], 'q' => [false, false]]],
    ['member', true, ['made' => [false, false], 'given' => [false, false]]],
    ['viewer', false, ['made' => [false, false], 'given' => [false, false], 'other' => [false, false], 'q' => [true, true]]],
    ['own only, member', false, ['made' => [true, true], 'given' => [true, false], 'other' => [false, false]]],
    ['own only, viewer', false, ['made' => [false, false], 'given' => [false, false], 'other' => [false, false]]],
    ['sees all, in nothing', false, ['made' => [false, false], 'other' => [false, false]]],
    ['may only update', false, ['made' => [true, false], 'other' => [true, false]]],
    ['may only delete', false, ['made' => [false, true], 'other' => [false, true]]],
])->group('auth', 'scope', 'rbac');

it('says of a project whether the caller may make a task in it, exactly as POST /tasks then answers', function (string $who, bool $archived, bool $inP, ?bool $inQ) {
    ['tenant' => $tenant, 'caller' => $caller, 'p' => $p, 'q' => $q] = tsWorld($who, $archived);
    $rows = array_column((array) tsCall($caller['token'], $tenant, 'GET', '/api/v1/projects')->assertOk()->json('data'), 'abilities', 'id');

    foreach (array_filter([$p => $inP, $q => $inQ], is_bool(...)) as $project => $expected) {
        $told = tsCall($caller['token'], $tenant, 'GET', "/api/v1/projects/{$project}")->assertOk()->json('data.abilities.create_task');
        expect($told)->toBe($expected)
            ->and($rows[$project]['create_task'])->toBe($expected)
            ->and(tsCall($caller['token'], $tenant, 'POST', TS_TASKS, ['project_id' => $project, 'title' => 'New'])->isSuccessful())->toBe($expected);
    }
})->with([
    ['admin', false, true, true],
    ['admin', true, false, true],
    ['views everything', false, false, false],
    ['workspace owner', false, true, null],
    ['workspace owner', true, false, null],
    ['manager', false, true, false],
    ['member', false, true, false],
    ['viewer', false, false, true],
    ['own only, member', false, true, false],
    ['own only, viewer', false, false, true],
    ['sees all, in nothing', false, false, false],
])->group('auth', 'scope', 'rbac');

it('names the assignee without their e-mail address, also one whose membership is suspended, and tells it all after every change', function () {
    ['tenant' => $tenant, 'caller' => $caller, 'p' => $p, 't' => $t] = tsWorld('manager');
    $lan = tsNamed($tenant, $p, 'Lan');
    $away = tsNamed($tenant, $p, 'Away', 'SUSPENDED');
    $call = fn (string $method, string $uri, array $body = []) => tsCall($caller['token'], $tenant, $method, $uri, $body)->assertSuccessful();
    $all = ['update' => true, 'delete' => true];

    $made = $call('POST', TS_TASKS, ['project_id' => $p, 'title' => 'New', 'assignee_id' => $lan['user']]);
    $uri = TS_TASKS.'/'.$made->json('data.id');
    $row = fn () => Fx::db()->table('tasks')->where('id', $made->json('data.id'))->sole();
    $answers = [
        $made,
        $call('PATCH', $uri, ['title' => 'Renamed']),
        $call('POST', $uri.'/status', ['status' => 'DONE']),
        $call('POST', $uri.'/move', ['column_id' => Fx::columnOf($p, 'TODO'), 'after_task_id' => null, 'board_version' => $row()->board_version]),
    ];
    foreach ($answers as $answer) {
        expect($answer->json('data.assignee_name'))->toBe('Lan')->and($answer->json('data.abilities'))->toBe($all)
            ->and($answer->getContent())->not->toContain('secret.test');
    }
    expect($call('PATCH', $uri, ['assignee_id' => null])->json('data.assignee_name'))->toBeNull();

    Fx::db()->table('tasks')->where('id', $t['other'])->update(['assignee_tenant_user_id' => $away['tu']]);
    $list = $call('GET', TS_TASKS.'?filter[project_id]='.$p);
    $board = $call('GET', "/api/v1/projects/{$p}/board");
    $cards = array_merge(...array_column((array) $board->json('data.columns'), 'tasks'));
    foreach ([(array) $list->json('data'), $cards] as $tasks) {
        $names = array_column($tasks, 'assignee_name', 'id');
        expect($names[$t['other']])->toBe('Away')->and($names[$t['made']])->toBeNull()
            ->and($names[$t['given']])->toBe(User::query()->findOrFail($caller['user'])->full_name);
    }
    expect($list->getContent().$board->getContent())->not->toContain('secret.test');
})->group('auth', 'sec');

// --- The board --------------------------------------------------------------------------------------------------

it('shows every column in order with its first 50 cards and its total, and the task list goes on from there', function () {
    ['tenant' => $tenant, 'caller' => $caller, 'p' => $p] = tsWorld('member');
    $extra = Fx::projectColumn($tenant, $p, 'Later');
    $todo = Fx::columnOf($p, 'TODO');
    Fx::db()->table('tasks')->where('project_id', $p)->update(['deleted_at' => now()]); // none of these is a card
    $ids = [];
    foreach (range(1, 53) as $i) {
        // Made last first, so neither the order of making nor the number is the order of the board.
        $ids[54 - $i] = Fx::task($tenant, $p, ['title' => 'card', 'description' => 'LONG TEXT', 'position' => (54 - $i) * 10]);
    }
    ksort($ids);
    $done = Fx::task($tenant, $p, ['status' => 'DONE']);

    $answer = tsCall($caller['token'], $tenant, 'GET', "/api/v1/projects/{$p}/board")->assertOk();
    $columns = array_column((array) $answer->json('data.columns'), null, 'id');
    $order = Fx::db()->table('project_columns')->where('project_id', $p)->orderBy('position')->pluck('id')->all();

    expect($answer->json('data.cards_per_column'))->toBe(50)
        ->and(array_keys($columns))->toBe($order)->and($order)->toContain($extra)->toHaveCount(6)
        ->and(array_column($columns[$todo]['tasks'], 'id'))->toBe(array_slice(array_values($ids), 0, 50))
        ->and($columns[$todo]['total'])->toBe(53)
        ->and($columns[$extra]['total'])->toBe(0)->and($columns[$extra]['tasks'])->toBe([])
        ->and(array_column($columns[Fx::columnOf($p, 'DONE')]['tasks'], 'id'))->toBe([$done])
        ->and($columns[Fx::columnOf($p, 'DONE')]['total'])->toBe(1)
        ->and($answer->getContent())->not->toContain('LONG TEXT')
        ->and(array_intersect(['description', 'column_total'], array_keys($columns[$todo]['tasks'][0])))->toBe([]);

    $rest = tsCall($caller['token'], $tenant, 'GET', TS_TASKS."?filter[project_id]={$p}&filter[column_id]={$todo}&sort=position&per_page=50&page=2")->assertOk();
    expect($rest->json('data.*.id'))->toBe(array_slice(array_values($ids), 50));
})->group('auth');

it('filters the board like the list, keeps the empty columns, and counts only what matches', function (string $query, array $expected) {
    ['tenant' => $tenant, 'caller' => $caller, 'p' => $p, 't' => $t] = tsWorld('manager');
    $label = Fx::projectLabel($tenant, $p);
    $sprint = Fx::sprint($tenant, $p);
    Fx::taskLabel($tenant, $p, $t['made'], $label);
    $db = Fx::db();
    $db->table('tasks')->where('id', $t['made'])->update(['title' => 'Sign in 100%', 'priority' => 'URGENT', 'sprint_id' => $sprint]);

    $uri = '?'.strtr($query, [':label' => $label, ':sprint' => $sprint, ':me' => $caller['user']]);
    $columns = (array) tsCall($caller['token'], $tenant, 'GET', "/api/v1/projects/{$p}/board{$uri}")->assertOk()->json('data.columns');
    $listed = (array) tsCall($caller['token'], $tenant, 'GET', TS_TASKS.$uri."&filter[project_id]={$p}")->assertOk()->json('data.*.id');
    $shown = array_column(array_merge(...array_column($columns, 'tasks')), 'id');

    expect($shown)->toEqualCanonicalizing(array_map(fn (string $name) => $t[$name], $expected))->toEqualCanonicalizing($listed)
        ->and(array_sum(array_column($columns, 'total')))->toBe(count($expected))
        ->and($columns)->toHaveCount(5);
})->with([
    'search' => ['filter[q]=IN%20100%25', ['made']],
    'search for a wildcard' => ['filter[q]=_', []],
    'priority' => ['filter[priority]=URGENT', ['made']],
    'status' => ['filter[status]=DONE', []],
    'assignee' => ['filter[assignee_id]=:me', ['given']],
    'creator' => ['filter[created_by]=:me', ['made']],
    'label' => ['filter[label_id]=:label', ['made']],
    'sprint' => ['filter[sprint_id]=:sprint', ['made']],
    'backlog' => ['filter[sprint_id]=none', ['given', 'other']],
    'two at once' => ['filter[sprint_id]=none&filter[created_by]=:me', []],
])->group('auth');

it('shows only the cards the task.view scope reaches, and needs both permissions and the project', function () {
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    [$p, $q] = [Fx::project($tenant, $ws, 'P', 'ACTIVE'), Fx::project($tenant, $ws, 'Q', 'ACTIVE')];
    $board = fn (array $who, string $project) => tsCall($who['token'], $tenant, 'GET', "/api/v1/projects/{$project}/board");
    $solo = tsPerson($tenant, ['project.view' => 'PARTICIPANT', 'task.view' => 'OWN']);
    $all = tsPerson($tenant, ['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT']);
    $looksOnly = tsPerson($tenant, ['project.view' => 'TENANT', 'task.view' => 'PARTICIPANT']);
    $noTasks = tsPerson($tenant, ['project.view' => 'TENANT']);
    $noProjects = tsPerson($tenant, ['task.view' => 'TENANT']);
    foreach ([$solo, $all] as $who) {
        Fx::projectMember($tenant, $p, $who['tu'], 'MEMBER');
    }
    $mine = Fx::task($tenant, $p, ['created_by' => $solo['user']]);
    $given = Fx::task($tenant, $p, ['assignee_tenant_user_id' => $solo['tu']]);
    Fx::task($tenant, $p);
    Fx::task($tenant, $q, ['created_by' => $solo['user']]);
    $todo = fn (array $who) => $board($who, $p)->assertOk()->json('data.columns.0');

    expect(array_column($todo($solo)['tasks'], 'id'))->toEqualCanonicalizing([$mine, $given])->and($todo($solo)['total'])->toBe(2)
        ->and($todo($all)['total'])->toBe(3)
        // Sees the project but none of its tasks: the columns, and not how many cards there are.
        ->and($todo($looksOnly)['tasks'])->toBe([])->and($todo($looksOnly)['total'])->toBe(0);
    $board($solo, $q)->assertForbidden();
    $board($noTasks, $p)->assertForbidden();
    $board($noProjects, $p)->assertForbidden();

    $foreign = Fx::tenant();
    $board($looksOnly, Fx::project($foreign, Fx::workspace($foreign), 'Y'))->assertNotFound();
    Fx::db()->table('projects')->where('id', $p)->update(['deleted_at' => now()]);
    $board($all, $p)->assertNotFound();
})->group('auth', 'scope', 'sec', 'tenant');

it('refuses what the board does not take', function (string $query, string $field) {
    ['tenant' => $tenant, 'caller' => $caller, 'p' => $p] = tsWorld('member');
    $errors = tsCall($caller['token'], $tenant, 'GET', "/api/v1/projects/{$p}/board?{$query}")->assertUnprocessable()->json('error.details.fields');
    expect(array_keys((array) $errors))->toBe([$field]);
})->with([
    'an unknown status' => ['filter[status]=OPEN', 'filter.status'],
    'a sprint that is no id' => ['filter[sprint_id]=x', 'filter.sprint_id'],
    'a sort' => ['sort=title', 'sort'],
    'another project' => ['filter[project_id]=0198a1c2-0000-7000-8000-0000000000fe', 'filter'],
    'a column' => ['filter[column_id]=0198a1c2-0000-7000-8000-0000000000fe', 'filter'],
    'an unknown filter' => ['filter[title]=x', 'filter'],
])->group('auth');

it('reads the board, and a list over many projects, with a constant number of queries', function (string $scope) {
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    $tenant = Fx::tenant();
    $caller = tsPerson($tenant, array_fill_keys(TS_ALL, $scope) + ['project.view' => 'PARTICIPANT']);
    if ($scope === 'OWN') {
        $caller = tsPerson($tenant, [...array_fill_keys(TS_ALL, 'OWN'), 'project.view' => 'PARTICIPANT']);
    }
    $ws = Fx::workspace($tenant, 'WS');
    $p = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    Fx::projectMember($tenant, $p, $caller['tu'], 'MEMBER');
    $label = Fx::projectLabel($tenant, $p);
    Fx::taskLabel($tenant, $p, Fx::task($tenant, $p, ['created_by' => $caller['user'], 'assignee_tenant_user_id' => $caller['tu']]), $label);
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = preg_replace('/\(\?(, \?)*\)/', '(?...)', $query->sql);
    });
    $queries = function (string $uri) use ($caller, $tenant, &$log): array {
        $log = [];
        tsCall($caller['token'], $tenant, 'GET', $uri)->assertOk();

        return $log;
    };
    $uris = ["/api/v1/projects/{$p}/board", TS_TASKS.'?per_page=100', '/api/v1/projects?per_page=100'];
    array_map($queries, $uris); // warms what is cached for the person
    $few = array_map($queries, $uris);

    foreach (range(1, 12) as $i) {
        $other = tsNamed($tenant, $p, "Person{$i}");
        $column = Fx::projectColumn($tenant, $p, "C{$i}");
        Fx::taskLabel($tenant, $p, Fx::task($tenant, $p, ['created_by' => $caller['user'], 'assignee_tenant_user_id' => $other['tu'], 'column_id' => $column]), $label);
        $q = Fx::project($tenant, Fx::workspace($tenant, "W{$i}"), "Q{$i}", 'ACTIVE');
        Fx::projectMember($tenant, $q, $caller['tu'], 'MEMBER');
        Fx::task($tenant, $q, ['created_by' => $caller['user']]);
    }
    $many = array_map($queries, $uris);
    Carbon::setTestNow();

    expect($many)->toBe($few)
        ->and(tsCall($caller['token'], $tenant, 'GET', $uris[1])->json('meta.total'))->toBe(25);
})->with(['TENANT', 'PARTICIPANT', 'OWN'])->group('auth', 'scope');
