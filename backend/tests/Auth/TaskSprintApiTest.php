<?php

use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-05, step 5.3: the sprint of a task (sprint_id on create and change) and filter[sprint_id]. Completing a sprint is
// in SprintApiTest. Every case runs through the HTTP API.

const TSP_MISSING = '0198a1c2-0000-7000-8000-0000000000fc';

/**
 * Project P (ACTIVE) with the sprints done (COMPLETED), now (ACTIVE) and next (PLANNED), and the cards a (now), b (backlog),
 * c (now), d (done) in TODO, in that order; other is a PLANNED sprint of project Q, foreign one of another tenant. People,
 * with task.*: mem MEMBER and vie VIEWER of P at PARTICIPANT; solo MEMBER at OWN, who made a and b; admin at TENANT.
 *
 * @return array{tenant: string, project: string, s: array<string, string>, t: array<string, string>, tokens: array<string, string>}
 */
function tspWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    $project = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    $elsewhere = Fx::tenant();
    $s = [
        'done' => Fx::sprint($tenant, $project, '2027-01-04', '2027-01-17', 'COMPLETED'),
        'now' => Fx::sprint($tenant, $project, '2027-01-18', '2027-01-31', 'ACTIVE'),
        'next' => Fx::sprint($tenant, $project, '2027-02-01', '2027-02-14'),
        'other' => Fx::sprint($tenant, Fx::project($tenant, $ws, 'Q', 'ACTIVE')),
        'foreign' => Fx::sprint($elsewhere, Fx::project($elsewhere, Fx::workspace($elsewhere), 'X', 'ACTIVE')),
    ];

    [$tokens, $users] = [[], []];
    foreach (['mem' => 'MEMBER', 'vie' => 'VIEWER', 'solo' => 'MEMBER', 'admin' => null] as $name => $role) {
        $scope = ['admin' => 'TENANT', 'solo' => 'OWN'][$name] ?? 'PARTICIPANT';
        $user = ScopeFixtures::person($tenant, null, ['task.view' => $scope, 'task.update' => $scope, 'task.create' => $name === 'solo' ? 'PARTICIPANT' : $scope]);
        if ($role !== null) {
            Fx::projectMember($tenant, $project, (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id'), $role);
        }
        $tokens[$name] = ScopeFixtures::token($user);
        $users[$name] = (string) $user->id;
    }

    $t = [];
    foreach (['a' => 'now', 'b' => null, 'c' => 'now', 'd' => 'done'] as $title => $sprint) {
        $t[$title] = Fx::task($tenant, $project, ['title' => $title, 'sprint_id' => $sprint === null ? null : $s[$sprint], 'created_by' => $users[in_array($title, ['a', 'b'], true) ? 'solo' : 'mem']]);
    }
    Fx::db()->table('projects')->where('id', $project)->update(['next_task_number' => 100]);

    return compact('tenant', 'project', 's', 't', 'tokens');
}

/**
 * @param  array{tenant: string, tokens: array<string, string>, ...}  $world
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function tspCall(array $world, string $who, string $method, string $path, array $body = []): TestResponse
{
    return Http::send($method, '/api/v1/tasks'.$path, ['Authorization' => 'Bearer '.$world['tokens'][$who], 'X-Tenant-ID' => $world['tenant']], $body);
}

function tspRow(string $task): stdClass
{
    return Fx::db()->table('tasks')->where('id', $task)->sole();
}

it('makes a task in a planned or a running sprint, or in the backlog, and says so in the audit entry', function (?string $sprint) {
    $world = tspWorld();
    $id = $sprint === null ? null : $world['s'][$sprint];

    $created = tspCall($world, 'mem', 'POST', '', ['project_id' => $world['project'], 'title' => 'New', ...($id === null ? [] : ['sprint_id' => strtoupper($id)])])
        ->assertCreated()->assertJsonPath('data.sprint_id', $id);

    $entry = Fx::db()->table('audit_logs')->where('resource_id', $created->json('data.id'))->sole();
    expect(json_decode((string) $entry->new_values, true))->toMatchArray([
        'sprint_id' => $id, 'sprint' => $id === null ? null : Fx::db()->table('sprints')->where('id', $id)->value('name'),
    ]);
})->with(['planned' => ['next'], 'running' => ['now'], 'backlog' => [null]])->group('auth');

it('puts a task in a sprint, in another and back in the backlog, and leaves its place on the board', function () {
    $world = tspWorld();
    $task = $world['t']['b'];
    $before = tspRow($task);
    $put = fn (?string $sprint) => tspCall($world, 'mem', 'PATCH', "/{$task}", ['sprint_id' => $sprint])->assertOk()->assertJsonPath('data.sprint_id', $sprint === null ? null : strtolower($sprint));

    $put($world['s']['now']);
    $put(strtoupper($world['s']['now'])); // the same: writes nothing
    $put($world['s']['next']);
    $put(null);
    $put(null);

    $entries = Fx::db()->table('audit_logs')->where('resource_id', $task)->orderBy('created_at')->orderBy('id')->get();
    $sprint = fn (?string $name) => ['sprint_id' => $name === null ? null : $world['s'][$name], 'sprint' => ['now' => 'Sprint 2027-01-18', 'next' => 'Sprint 2027-02-01'][$name ?? ''] ?? null];
    expect($entries->map(fn ($entry) => [$entry->action, json_decode((string) $entry->old_values, true), json_decode((string) $entry->new_values, true)])->all())->toEqual([
        ['task.updated', $sprint(null), $sprint('now')],
        ['task.updated', $sprint('now'), $sprint('next')],
        ['task.updated', $sprint('next'), $sprint(null)],
    ]);
    $after = tspRow($task);
    expect([$after->column_id, $after->position, $after->board_version, $after->status])->toBe([$before->column_id, $before->position, $before->board_version, $before->status]);
})->group('auth');

it('refuses a sprint that is not of the project, changing nothing', function (string $case) {
    $world = tspWorld();
    $sprint = $world['s'][$case] ?? TSP_MISSING;
    $before = Fx::db()->table('tasks')->orderBy('id')->get()->toJson();

    tspCall($world, 'admin', 'POST', '', ['project_id' => $world['project'], 'title' => 'New', 'sprint_id' => $sprint])->assertUnprocessable()->assertJsonPath('error.code', 'task_sprint_invalid');
    tspCall($world, 'admin', 'PATCH', "/{$world['t']['b']}", ['title' => 'Other', 'sprint_id' => $sprint])->assertUnprocessable()->assertJsonPath('error.code', 'task_sprint_invalid');

    expect(Fx::db()->table('tasks')->orderBy('id')->get()->toJson())->toBe($before);
})->with(['of another project' => ['other'], 'of another tenant' => ['foreign'], 'missing' => ['missing']])->group('auth', 'tenant');

it('puts nothing in a completed sprint, while the tasks there may change and leave', function () {
    $world = tspWorld();
    $done = $world['s']['done'];

    tspCall($world, 'mem', 'POST', '', ['project_id' => $world['project'], 'title' => 'New', 'sprint_id' => $done])->assertConflict()->assertJsonPath('error.code', 'sprint_completed');
    tspCall($world, 'mem', 'PATCH', "/{$world['t']['b']}", ['sprint_id' => $done])->assertConflict()->assertJsonPath('error.code', 'sprint_completed');
    expect(tspRow($world['t']['b'])->sprint_id)->toBeNull();

    // A form that sends the sprint back as it is changes the title only.
    tspCall($world, 'mem', 'PATCH', "/{$world['t']['d']}", ['title' => 'D', 'sprint_id' => $done])->assertOk()->assertJsonPath('data.title', 'D')->assertJsonPath('data.sprint_id', $done);
    tspCall($world, 'mem', 'PATCH', "/{$world['t']['d']}", ['sprint_id' => $world['s']['now']])->assertOk()->assertJsonPath('data.sprint_id', $world['s']['now']);
})->group('auth');

it('refuses a sprint_id that is no id', function () {
    $world = tspWorld();

    foreach ([['POST', '', ['project_id' => $world['project'], 'title' => 'New', 'sprint_id' => 'none']], ['PATCH', "/{$world['t']['b']}", ['sprint_id' => 'none']]] as [$method, $path, $body]) {
        tspCall($world, 'admin', $method, $path, $body)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['fields' => ['sprint_id']]]]);
    }
})->group('auth');

it('changes the sprint of a task only for who may change the task', function (string $who, string $task, int $status) {
    $world = tspWorld();
    $before = tspRow($world['t'][$task])->sprint_id;

    tspCall($world, $who, 'PATCH', "/{$world['t'][$task]}", ['sprint_id' => $world['s']['next']])->assertStatus($status);

    expect(tspRow($world['t'][$task])->sprint_id)->toBe($status === 200 ? $world['s']['next'] : $before);
})->with([
    'MEMBER' => ['mem', 'a', 200],
    'TENANT' => ['admin', 'a', 200],
    'OWN, a task of theirs' => ['solo', 'a', 200],
    'OWN, a task of someone else' => ['solo', 'c', 403],
    'VIEWER' => ['vie', 'a', 403],
])->group('auth', 'scope', 'rbac');

it('gives a subtask a sprint of its own', function () {
    $world = tspWorld();

    $child = tspCall($world, 'mem', 'POST', '', ['project_id' => $world['project'], 'title' => 'child', 'parent_task_id' => $world['t']['a'], 'sprint_id' => $world['s']['next']])->assertCreated();
    tspCall($world, 'mem', 'PATCH', "/{$world['t']['a']}", ['sprint_id' => null])->assertOk();

    expect(tspRow((string) $child->json('data.id'))->sprint_id)->toBe($world['s']['next']);
})->group('auth');

it('lists the tasks of a sprint or of the backlog, within the scope', function () {
    $world = tspWorld();
    $titles = fn (string $who, string $sprint) => tspCall($world, $who, 'GET', "?sort=title&filter[sprint_id]={$sprint}")->assertOk()->json('data.*.title');

    expect($titles('vie', $world['s']['now']))->toBe(['a', 'c'])
        ->and($titles('vie', $world['s']['done']))->toBe(['d'])
        ->and($titles('vie', $world['s']['next']))->toBe([])
        ->and($titles('vie', 'none'))->toBe(['b'])
        ->and($titles('solo', $world['s']['now']))->toBe(['a'])
        ->and($titles('admin', $world['s']['foreign']))->toBe([]);
    foreach (['filter[sprint_id]=NONE', 'filter[sprint_id]=x', 'filter[sprint_id][]=none', 'filter[sprint_id]='] as $bad) {
        tspCall($world, 'vie', 'GET', "?{$bad}")->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    }
})->group('auth', 'scope');

it('keeps the order of the whole board when a card is dragged on a board that shows one sprint', function () {
    $world = tspWorld();
    $column = Fx::columnOf($world['project'], 'TODO');
    $board = fn (string $filter = '') => tspCall($world, 'mem', 'GET', "?filter[project_id]={$world['project']}&filter[column_id]={$column}&sort=position{$filter}")->assertOk()->json('data.*.title');
    $sprint = "&filter[sprint_id]={$world['s']['now']}";
    expect($board())->toBe(['a', 'b', 'c', 'd'])->and($board($sprint))->toBe(['a', 'c']);

    // Whoever drags sees a and c only; b, between them, is not on that board.
    tspCall($world, 'mem', 'POST', "/{$world['t']['c']}/move", ['column_id' => $column, 'after_task_id' => $world['t']['a'], 'board_version' => 1])->assertOk()->assertJsonPath('data.sprint_id', $world['s']['now']);
    expect($board())->toBe(['a', 'c', 'b', 'd'])->and($board($sprint))->toBe(['a', 'c']);

    tspCall($world, 'mem', 'POST', "/{$world['t']['a']}/move", ['column_id' => $column, 'after_task_id' => $world['t']['c'], 'board_version' => 1])->assertOk();
    expect($board())->toBe(['c', 'a', 'b', 'd'])->and($board($sprint))->toBe(['c', 'a']);

    // Another sprint does not move the card.
    tspCall($world, 'mem', 'PATCH', "/{$world['t']['b']}", ['sprint_id' => $world['s']['now']])->assertOk();
    expect($board())->toBe(['c', 'a', 'b', 'd'])->and($board($sprint))->toBe(['c', 'a', 'b']);
})->group('auth');
