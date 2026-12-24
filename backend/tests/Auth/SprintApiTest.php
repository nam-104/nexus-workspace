<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-05, steps 5.2 and 5.3: /projects/{project}/sprints (list, create, show, change, start, complete, delete). Every case runs through
// the HTTP API.

const SPRINT_MISSING = '0198a1c2-0000-7000-8000-0000000000fd';

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function sprintCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * Projects P (ACTIVE), Q (ACTIVE) and A (ARCHIVED) of one workspace. People, with project.view and project.update at
 * PARTICIPANT unless said: mgr MANAGER, mem MEMBER and vie VIEWER of P and A; own OWNER of the workspace; out in nothing;
 * admin (TENANT) in nothing; none holds no permission.
 *
 * @return array{tenant: string, p: array<string, string>, tokens: array<string, string>}
 */
function sprintWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant, 'alpha');
    $p = [
        'P' => Fx::project($tenant, $ws, 'P', 'ACTIVE'),
        'Q' => Fx::project($tenant, $ws, 'Q', 'ACTIVE'),
        'A' => Fx::project($tenant, $ws, 'A', 'ARCHIVED', 'COMPLETED'),
    ];

    $tokens = [];
    foreach (['mgr' => 'MANAGER', 'mem' => 'MEMBER', 'vie' => 'VIEWER', 'own' => null, 'out' => null, 'admin' => null, 'none' => null] as $name => $role) {
        $scope = $name === 'admin' ? 'TENANT' : 'PARTICIPANT';
        $user = ScopeFixtures::person($tenant, null, $name === 'none' ? [] : ['project.view' => $scope, 'project.update' => $scope]);
        $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
        if ($role !== null) {
            Fx::projectMember($tenant, $p['P'], $tu, $role);
            Fx::projectMember($tenant, $p['A'], $tu, $role);
        }
        if ($name === 'own') {
            Fx::workspaceMember($tenant, $ws, $tu, 'OWNER');
        }
        $tokens[$name] = ScopeFixtures::token($user);
    }

    return compact('tenant', 'p', 'tokens');
}

function sprintUri(string $project, ?string $sprint = null): string
{
    return "/api/v1/projects/{$project}/sprints".($sprint === null ? '' : "/{$sprint}");
}

/** Every sprint there is, to tell whether a refused call left something behind. */
function sprintRows(): string
{
    return Fx::db()->table('sprints')->orderBy('id')->get()->toJson();
}

/** @return array{action: string, old: mixed, new: mixed} the only audit entry about the sprint */
function sprintAudit(string $id): array
{
    $entry = Fx::db()->table('audit_logs')->where('resource_type', 'sprint')->where('resource_id', $id)->sole();

    return ['action' => (string) $entry->action, 'old' => json_decode((string) $entry->old_values, true), 'new' => json_decode((string) $entry->new_values, true)];
}

it('lists and shows the sprints of the project only, by their first day, an archived one too', function () {
    $world = sprintWorld();
    [$tenant, $p, $vie] = [$world['tenant'], $world['p'], $world['tokens']['vie']];
    $later = Fx::sprint($tenant, $p['P'], '2027-02-01', '2027-02-14');
    $done = Fx::sprint($tenant, $p['P'], '2027-01-04', '2027-01-17', 'COMPLETED');
    $old = Fx::sprint($tenant, $p['A']);
    $foreign = Fx::sprint($tenant, $p['Q']);
    $ids = fn (string $uri) => array_column((array) sprintCall($vie, $tenant, 'GET', $uri)->assertOk()->json('data'), 'id');

    expect($ids(sprintUri($p['P'])))->toBe([$done, $later])
        ->and($ids(sprintUri($p['P']).'?sort=-start_date'))->toBe([$later, $done])
        ->and($ids(sprintUri($p['P']).'?filter[status]=PLANNED'))->toBe([$later])
        ->and($ids(sprintUri($p['A'])))->toBe([$old]);
    sprintCall($vie, $tenant, 'GET', sprintUri($p['P'], $later))->assertOk()->assertJsonPath('data.start_date', '2027-02-01')->assertJsonPath('data.end_date', '2027-02-14');
    sprintCall($vie, $tenant, 'GET', sprintUri($p['P'], $foreign))->assertNotFound();
    sprintCall($vie, $tenant, 'GET', sprintUri($p['Q']))->assertForbidden();
    sprintCall($vie, $tenant, 'GET', sprintUri($p['Q'], $foreign))->assertForbidden();
    sprintCall($vie, $tenant, 'GET', sprintUri($p['P']).'?filter[status]=OPEN')->assertUnprocessable();
})->group('auth', 'scope');

it('creates a planned sprint, with an audit entry', function () {
    $world = sprintWorld();
    $body = ['name' => 'Sprint 1', 'goal' => "Đăng nhập bằng passkey\nvà bằng mã", 'start_date' => '2027-01-04', 'end_date' => '2027-01-17'];

    $created = sprintCall($world['tokens']['mgr'], $world['tenant'], 'POST', sprintUri($world['p']['P']), $body)->assertCreated();

    expect($created->json('data'))->toMatchArray([...$body, 'project_id' => $world['p']['P'], 'status' => 'PLANNED', 'started_at' => null, 'completed_at' => null])
        ->and(sprintAudit((string) $created->json('data.id')))->toEqual(['action' => 'sprint.created', 'old' => null, 'new' => ['project_id' => $world['p']['P'], ...$body]]);
})->group('auth');

it('lets the MANAGER, the OWNER of the workspace and TENANT change sprints, and nobody else', function (string $who, bool $allowed) {
    $world = sprintWorld();
    $project = $world['p']['P'];
    [$first, $second] = [Fx::sprint($world['tenant'], $project), Fx::sprint($world['tenant'], $project)];
    $call = fn (string $method, string $uri, array $body = []) => sprintCall($world['tokens'][$who], $world['tenant'], $method, $uri, $body);
    $before = sprintRows();

    $call('POST', sprintUri($project), ['name' => 'new', 'start_date' => '2028-01-01', 'end_date' => '2028-01-14'])->assertStatus($allowed ? 201 : 403);
    $call('PATCH', sprintUri($project, $first), ['name' => 'renamed'])->assertStatus($allowed ? 200 : 403);
    $call('POST', sprintUri($project, $first).'/start')->assertStatus($allowed ? 200 : 403);
    $call('POST', sprintUri($project, $first).'/complete', ['target_sprint_id' => null])->assertStatus($allowed ? 200 : 403);
    $call('DELETE', sprintUri($project, $second))->assertStatus($allowed ? 204 : 403);

    expect(sprintRows() === $before)->toBe(! $allowed);
})->with([
    'MANAGER' => ['mgr', true],
    'OWNER of the workspace' => ['own', true],
    'TENANT' => ['admin', true],
    'MEMBER' => ['mem', false],
    'VIEWER' => ['vie', false],
    'outside the project' => ['out', false],
    'without the permission' => ['none', false],
])->group('auth', 'scope', 'rbac');

it('refuses bad input', function (string $method, array $body, string $field) {
    $world = sprintWorld();
    $project = $world['p']['P'];
    $sprint = Fx::sprint($world['tenant'], $project);
    $before = sprintRows();
    $body = $method === 'POST' ? array_filter([...['name' => 'x', 'start_date' => '2027-06-01', 'end_date' => '2027-06-14'], ...$body], fn ($value) => $value !== 'MISSING') : $body;

    $response = sprintCall($world['tokens']['admin'], $world['tenant'], $method, sprintUri($project, $method === 'POST' ? null : $sprint), $body)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(array_keys((array) $response->json('error.details.fields')))->toBe([$field])
        ->and(sprintRows())->toBe($before);
})->with([
    'no name' => ['POST', ['name' => 'MISSING'], 'name'],
    'a long name' => ['POST', ['name' => str_repeat('a', 101)], 'name'],
    'a control character' => ['POST', ['name' => "a\x07b"], 'name'],
    'a long goal' => ['POST', ['goal' => str_repeat('a', 2001)], 'goal'],
    'a goal the database cannot hold' => ['POST', ['goal' => "a\0b"], 'goal'],
    'no first day' => ['POST', ['start_date' => 'MISSING'], 'start_date'],
    'no last day' => ['POST', ['end_date' => 'MISSING'], 'end_date'],
    'a day that does not exist' => ['POST', ['end_date' => '2027-02-30'], 'end_date'],
    'a moment for a day' => ['POST', ['start_date' => '2027-06-01T00:00:00Z'], 'start_date'],
    'a year the database does not know' => ['POST', ['start_date' => '0000-01-01'], 'start_date'],
    'a status' => ['POST', ['status' => 'ACTIVE'], 'status'],
    'a change of nothing' => ['PATCH', [], 'name'],
    'a change to no name' => ['PATCH', ['name' => null], 'name'],
    'a change to no last day' => ['PATCH', ['end_date' => null], 'end_date'],
    'a change to a goal the database cannot hold' => ['PATCH', ['goal' => "a\0b"], 'goal'],
    'a status by hand' => ['PATCH', ['name' => 'x', 'status' => 'COMPLETED'], 'status'],
])->group('auth');

it('holds a sprint between 1 and 90 days, its last day included', function (string $end, int $status) {
    $world = sprintWorld();
    $uri = sprintUri($world['p']['P']);
    $sprint = Fx::sprint($world['tenant'], $world['p']['Q'], '2027-01-01', '2027-01-07');

    $created = sprintCall($world['tokens']['admin'], $world['tenant'], 'POST', $uri, ['name' => 'x', 'start_date' => '2027-01-01', 'end_date' => $end])->assertStatus($status === 200 ? 201 : $status);
    $changed = sprintCall($world['tokens']['admin'], $world['tenant'], 'PATCH', sprintUri($world['p']['Q'], $sprint), ['end_date' => $end])->assertStatus($status);
    if ($status !== 200) {
        $created->assertJsonPath('error.code', 'sprint_dates_invalid');
        $changed->assertJsonPath('error.code', 'sprint_dates_invalid');
        expect(Fx::db()->table('sprints')->where('id', $sprint)->value('end_date'))->toBe('2027-01-07');
    }
})->with([
    'one day' => ['2027-01-01', 200],
    '90 days' => ['2027-03-31', 200],
    '91 days' => ['2027-04-01', 422],
    'backwards' => ['2026-12-31', 422],
])->group('auth');

it('keeps the days of the sprints not completed apart, and names the one in the way', function () {
    $world = sprintWorld();
    [$admin, $tenant, $project] = [$world['tokens']['admin'], $world['tenant'], $world['p']['P']];
    $there = Fx::sprint($tenant, $project, '2027-01-11', '2027-01-20', 'ACTIVE');
    Fx::sprint($tenant, $project, '2027-01-01', '2027-01-10', 'COMPLETED');
    Fx::sprint($tenant, $world['p']['Q'], '2027-01-21', '2027-01-31');
    $create = fn (string $start, string $end) => sprintCall($admin, $tenant, 'POST', sprintUri($project), ['name' => 'x', 'start_date' => $start, 'end_date' => $end]);

    foreach ([['2027-01-20', '2027-01-25'], ['2027-01-05', '2027-01-11'], ['2027-01-13', '2027-01-14'], ['2027-01-01', '2027-01-31']] as [$start, $end]) {
        $create($start, $end)->assertConflict()->assertJsonPath('error.code', 'sprint_dates_overlap')
            ->assertJsonPath('error.details', ['sprint_id' => $there, 'start_date' => '2027-01-11', 'end_date' => '2027-01-20']);
    }
    // The days of a completed sprint and of another project are free, and so is the day next to a sprint.
    $create('2027-01-01', '2027-01-10')->assertCreated();
    $next = (string) $create('2027-01-21', '2027-01-31')->assertCreated()->json('data.id');

    sprintCall($admin, $tenant, 'PATCH', sprintUri($project, $next), ['start_date' => '2027-01-20'])->assertConflict()->assertJsonPath('error.code', 'sprint_dates_overlap');
    // Its own days are not in its way.
    sprintCall($admin, $tenant, 'PATCH', sprintUri($project, $next), ['start_date' => '2027-01-22', 'end_date' => '2027-02-01'])->assertOk();
})->group('auth');

it('changes only the fields sent, and writes nothing when nothing differs', function () {
    $world = sprintWorld();
    $sprint = Fx::sprint($world['tenant'], $world['p']['P'], '2027-01-04', '2027-01-17');
    $change = fn (array $body) => sprintCall($world['tokens']['mgr'], $world['tenant'], 'PATCH', sprintUri($world['p']['P'], $sprint), $body);
    $before = sprintRows();

    $change(['name' => 'Sprint 2027-01-04', 'goal' => null, 'start_date' => '2027-01-04'])->assertOk();
    expect(sprintRows())->toBe($before)->and(Fx::db()->table('audit_logs')->where('resource_id', $sprint)->exists())->toBeFalse();

    $change(['goal' => 'Xong đăng nhập', 'start_date' => '2027-01-04', 'end_date' => '2027-01-18'])->assertOk()
        ->assertJsonPath('data.name', 'Sprint 2027-01-04')->assertJsonPath('data.goal', 'Xong đăng nhập')->assertJsonPath('data.end_date', '2027-01-18');
    expect(sprintAudit($sprint))->toEqual(['action' => 'sprint.updated', 'old' => ['goal' => null, 'end_date' => '2027-01-17'], 'new' => ['goal' => 'Xong đăng nhập', 'end_date' => '2027-01-18']]);
})->group('auth');

it('settles the first day of a running sprint, and everything of a completed one', function () {
    $world = sprintWorld();
    [$tenant, $project] = [$world['tenant'], $world['p']['P']];
    $running = Fx::sprint($tenant, $project, '2027-01-04', '2027-01-17', 'ACTIVE');
    $completed = Fx::sprint($tenant, $project, '2026-12-01', '2026-12-14', 'COMPLETED');
    $change = fn (string $sprint, array $body) => sprintCall($world['tokens']['mgr'], $tenant, 'PATCH', sprintUri($project, $sprint), $body);
    $before = sprintRows();

    $change($running, ['name' => 'x', 'start_date' => '2027-01-05'])->assertConflict()->assertJsonPath('error.code', 'sprint_start_date_locked');
    $change($completed, ['name' => 'x'])->assertConflict()->assertJsonPath('error.code', 'sprint_completed');
    expect(sprintRows())->toBe($before);

    // The first day sent as it is, as a form does, is no change.
    $change($running, ['name' => 'x', 'goal' => 'y', 'start_date' => '2027-01-04', 'end_date' => '2027-01-20'])->assertOk()->assertJsonPath('data.end_date', '2027-01-20');
})->group('auth');

it('starts a planned sprint, one in a project at a time', function () {
    $world = sprintWorld();
    [$tenant, $project] = [$world['tenant'], $world['p']['P']];
    [$first, $second] = [Fx::sprint($tenant, $project), Fx::sprint($tenant, $project)];
    $completed = Fx::sprint($tenant, $project, null, null, 'COMPLETED');
    Fx::sprint($tenant, $world['p']['Q'], null, null, 'ACTIVE');
    $start = fn (string $sprint) => sprintCall($world['tokens']['mgr'], $tenant, 'POST', sprintUri($project, $sprint).'/start');

    $started = $start($first)->assertOk()->assertJsonPath('data.status', 'ACTIVE')->assertJsonPath('data.completed_at', null);
    expect(abs(now()->diffInSeconds((string) $started->json('data.started_at'))))->toBeLessThan(60)
        ->and(sprintAudit($first))->toBe(['action' => 'sprint.started', 'old' => ['status' => 'PLANNED'], 'new' => ['status' => 'ACTIVE']]);

    $before = sprintRows();
    $start($second)->assertConflict()->assertJsonPath('error.code', 'sprint_already_active')->assertJsonPath('error.details.sprint_id', $first);
    $start($first)->assertConflict()->assertJsonPath('error.code', 'sprint_not_planned')->assertJsonPath('error.details.status', 'ACTIVE');
    $start($completed)->assertConflict()->assertJsonPath('error.code', 'sprint_not_planned');
    expect(sprintRows())->toBe($before);
})->group('auth');

it('completes the running sprint and moves only its live tasks still to do', function (bool $toSprint) {
    $world = sprintWorld();
    [$tenant, $project] = [$world['tenant'], $world['p']['P']];
    $sprint = Fx::sprint($tenant, $project, null, null, 'ACTIVE');
    $next = Fx::sprint($tenant, $project);
    $old = ['updated_at' => '2026-01-01 00:00:00+00'];
    $tasks = [];
    foreach (['TODO', 'IN_PROGRESS', 'IN_REVIEW', 'DONE', 'CANCELLED'] as $status) {
        $tasks[$status] = Fx::task($tenant, $project, ['sprint_id' => $sprint, 'status' => $status, ...$old]);
    }
    $tasks['deleted'] = Fx::task($tenant, $project, ['sprint_id' => $sprint, 'deleted_at' => now(), ...$old]);
    $tasks['backlog'] = Fx::task($tenant, $project, $old);
    $tasks['next'] = Fx::task($tenant, $project, ['sprint_id' => $next, ...$old]);
    $rows = fn () => Fx::db()->table('tasks')->where('project_id', $project)->get()->keyBy('id');
    $before = $rows();
    $target = $toSprint ? $next : null;

    $completed = sprintCall($world['tokens']['mgr'], $tenant, 'POST', sprintUri($project, $sprint).'/complete', ['target_sprint_id' => $target])
        ->assertOk()->assertJsonPath('data.status', 'COMPLETED');

    expect(abs(now()->diffInSeconds((string) $completed->json('data.completed_at'))))->toBeLessThan(60);
    foreach ($tasks as $name => $id) {
        $moved = in_array($name, ['TODO', 'IN_PROGRESS', 'IN_REVIEW'], true);
        [$was, $is] = [$before[$id], $rows()[$id]];
        expect($is->sprint_id)->toBe($moved ? $target : $was->sprint_id, $name)
            ->and($is->updated_at !== $was->updated_at)->toBe($moved, $name)
            ->and([$is->status, $is->column_id, $is->position, $is->board_version])->toBe([$was->status, $was->column_id, $was->position, $was->board_version]);
    }
    expect(sprintAudit($sprint))->toEqual(['action' => 'sprint.completed', 'old' => ['status' => 'ACTIVE'], 'new' => ['status' => 'COMPLETED', 'task_count' => 3, 'moved_to_sprint_id' => $target]]);

    // The next one can start now.
    sprintCall($world['tokens']['mgr'], $tenant, 'POST', sprintUri($project, $next).'/start')->assertOk();
})->with(['to the next sprint' => [true], 'to the backlog' => [false]])->group('auth');

it('refuses to complete a sprint that is not running, or into one that is not planned here', function () {
    $world = sprintWorld();
    [$tenant, $project] = [$world['tenant'], $world['p']['P']];
    $running = Fx::sprint($tenant, $project, null, null, 'ACTIVE');
    $planned = Fx::sprint($tenant, $project);
    $completed = Fx::sprint($tenant, $project, null, null, 'COMPLETED');
    $task = Fx::task($tenant, $project, ['sprint_id' => $running]);
    $before = sprintRows();
    $complete = fn (string $sprint, array $body) => sprintCall($world['tokens']['mgr'], $tenant, 'POST', sprintUri($project, $sprint).'/complete', $body);

    foreach ([$planned => 'PLANNED', $completed => 'COMPLETED'] as $sprint => $status) {
        $complete($sprint, ['target_sprint_id' => null])->assertConflict()->assertJsonPath('error.code', 'sprint_not_active')->assertJsonPath('error.details.status', $status);
    }
    foreach ([$running, $completed, Fx::sprint($tenant, $world['p']['Q']), SPRINT_MISSING] as $target) {
        $complete($running, ['target_sprint_id' => $target])->assertUnprocessable()->assertJsonPath('error.code', 'sprint_target_invalid');
    }
    // Where the tasks go is never assumed.
    foreach ([[], ['target_sprint_id' => 'none']] as $body) {
        $complete($running, $body)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => ['target_sprint_id']]]]);
    }

    expect(Fx::db()->table('sprints')->where('project_id', $project)->orderBy('id')->get()->toJson())->toBe($before)
        ->and(Fx::db()->table('tasks')->where('id', $task)->value('sprint_id'))->toBe($running);
})->group('auth');

it('deletes a planned sprint only, and puts its tasks back in the backlog, the deleted ones too', function () {
    $world = sprintWorld();
    [$tenant, $project] = [$world['tenant'], $world['p']['P']];
    $sprint = Fx::sprint($tenant, $project, '2027-01-04', '2027-01-17');
    $other = Fx::sprint($tenant, $project);
    $tasks = [
        Fx::task($tenant, $project, ['sprint_id' => $sprint]),
        Fx::task($tenant, $project, ['sprint_id' => $sprint, 'deleted_at' => now()]),
    ];
    $stays = Fx::task($tenant, $project, ['sprint_id' => $other]);
    $delete = fn (string $id) => sprintCall($world['tokens']['mgr'], $tenant, 'DELETE', sprintUri($project, $id));

    $delete($sprint)->assertNoContent();

    expect(Fx::db()->table('sprints')->where('id', $sprint)->exists())->toBeFalse()
        ->and(Fx::db()->table('tasks')->whereIn('id', $tasks)->whereNull('sprint_id')->count())->toBe(2)
        ->and(Fx::db()->table('tasks')->where('id', $stays)->value('sprint_id'))->toBe($other)
        ->and(sprintAudit($sprint))->toEqual(['action' => 'sprint.deleted', 'old' => [
            'project_id' => $project, 'name' => 'Sprint 2027-01-04', 'goal' => null, 'start_date' => '2027-01-04', 'end_date' => '2027-01-17', 'task_count' => 1,
        ], 'new' => null]);

    foreach (['ACTIVE', 'COMPLETED'] as $status) {
        $kept = Fx::sprint($tenant, $project, null, null, $status);
        $delete($kept)->assertConflict()->assertJsonPath('error.code', 'sprint_not_planned')->assertJsonPath('error.details.status', $status);
        expect(Fx::db()->table('sprints')->where('id', $kept)->exists())->toBeTrue();
    }
})->group('auth');

it('answers 404 for a sprint of another project, and 409 for any change in an archived project', function () {
    $world = sprintWorld();
    [$admin, $tenant, $p] = [$world['tokens']['admin'], $world['tenant'], $world['p']];
    $foreign = Fx::sprint($tenant, $p['Q']);
    $old = Fx::sprint($tenant, $p['A']);
    $before = sprintRows();
    $changes = fn (string $project, string $sprint) => [
        ['PATCH', sprintUri($project, $sprint), ['name' => 'x']],
        ['POST', sprintUri($project, $sprint).'/start', []],
        ['POST', sprintUri($project, $sprint).'/complete', ['target_sprint_id' => null]],
        ['DELETE', sprintUri($project, $sprint), []],
    ];

    foreach ([...$changes($p['P'], $foreign), ...$changes($p['P'], SPRINT_MISSING)] as [$method, $uri, $body]) {
        sprintCall($admin, $tenant, $method, $uri, $body)->assertNotFound();
    }
    foreach ([['POST', sprintUri($p['A']), ['name' => 'x', 'start_date' => '2028-01-01', 'end_date' => '2028-01-14']], ...$changes($p['A'], $old)] as [$method, $uri, $body]) {
        sprintCall($admin, $tenant, $method, $uri, $body)->assertConflict()->assertJsonPath('error.code', 'project_archived');
    }
    expect(sprintRows())->toBe($before);
})->group('auth');

it('locks the project for update before it reads or changes a sprint', function (string $method, string $path, array $body) {
    $world = sprintWorld();
    $sprint = Fx::sprint($world['tenant'], $world['p']['P'], null, null, $path === '/{sprint}/complete' ? 'ACTIVE' : 'PLANNED');
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = strtolower($query->sql);
    });

    sprintCall($world['tokens']['admin'], $world['tenant'], $method, sprintUri($world['p']['P']).str_replace('{sprint}', $sprint, $path), $body)->assertSuccessful();

    $lock = array_key_first(array_filter($log, fn ($sql) => str_contains($sql, 'from "projects"') && str_contains($sql, 'for update')));
    $first = array_key_first(array_filter($log, fn ($sql) => str_contains($sql, '"sprints"')));
    expect($lock)->not->toBeNull()->and($first)->not->toBeNull()->and((int) $lock < (int) $first)->toBeTrue();
})->with([
    'create' => ['POST', '', ['name' => 'x', 'start_date' => '2028-01-01', 'end_date' => '2028-01-14']],
    'change' => ['PATCH', '/{sprint}', ['name' => 'x']],
    'start' => ['POST', '/{sprint}/start', []],
    'complete' => ['POST', '/{sprint}/complete', ['target_sprint_id' => null]],
    'delete' => ['DELETE', '/{sprint}', []],
])->group('auth');
