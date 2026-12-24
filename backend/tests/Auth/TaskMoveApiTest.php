<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-04, step 4.3: POST /tasks/{task}/move, and the cards of a column in the task list. Every case runs through the
// HTTP API.

const MOV_MISSING = '0198a1c2-0000-7000-8000-0000000000fe';

/**
 * Project P (ACTIVE) with the cards a, b, c, d in TODO (1024 apart) and x in DONE. People, with task.view and task.update:
 * mgr MANAGER, mem MEMBER and vie VIEWER of P at PARTICIPANT; out in nothing at PARTICIPANT; admin at TENANT in nothing;
 * solo MEMBER at OWN, who made a and c only; look MEMBER with task.view alone.
 *
 * @return array{tenant: string, project: string, t: array<string, string>, tokens: array<string, string>}
 */
function movWorld(string $status = 'ACTIVE'): array
{
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant), 'P', $status, $status === 'ARCHIVED' ? 'ACTIVE' : null);

    [$tokens, $users] = [[], []];
    foreach (['mgr' => 'MANAGER', 'mem' => 'MEMBER', 'vie' => 'VIEWER', 'out' => null, 'admin' => null, 'solo' => 'MEMBER', 'look' => 'MEMBER'] as $name => $role) {
        $scope = ['admin' => 'TENANT', 'solo' => 'OWN'][$name] ?? 'PARTICIPANT';
        $user = ScopeFixtures::person($tenant, null, $name === 'look' ? ['task.view' => $scope] : ['task.view' => $scope, 'task.update' => $scope]);
        if ($role !== null) {
            Fx::projectMember($tenant, $project, (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id'), $role);
        }
        $tokens[$name] = ScopeFixtures::token($user);
        $users[$name] = (string) $user->id;
    }
    $t = [];
    foreach (['a' => 'solo', 'b' => 'mgr', 'c' => 'solo', 'd' => 'mgr'] as $title => $by) {
        $t[$title] = Fx::task($tenant, $project, ['title' => $title, 'created_by' => $users[$by]]);
    }
    $t['x'] = Fx::task($tenant, $project, ['title' => 'x', 'status' => 'DONE']);

    return compact('tenant', 'project', 't', 'tokens');
}

/**
 * @param  array{tenant: string, project: string, t: array<string, string>, tokens: array<string, string>}  $world
 * @param  array<string, mixed>  $body  what to send instead
 * @return TestResponse<Response>
 */
function movMove(array $world, string $who, string $card, string $status, ?string $after, array $body = []): TestResponse
{
    return Http::send('POST', "/api/v1/tasks/{$world['t'][$card]}/move", ['Authorization' => 'Bearer '.$world['tokens'][$who], 'X-Tenant-ID' => $world['tenant']], $body + [
        'column_id' => Fx::columnOf($world['project'], $status),
        'after_task_id' => $after === null ? null : ($world['t'][$after] ?? $after),
        'board_version' => Fx::db()->table('tasks')->where('id', $world['t'][$card])->value('board_version'),
    ]);
}

/** The titles of the live cards of the first column of the status, in the order of the board. */
function movOrder(string $project, string $status = 'TODO'): string
{
    return implode('', Fx::db()->table('tasks')->where('column_id', Fx::columnOf($project, $status))->whereNull('deleted_at')->orderBy('position')->pluck('title')->all());
}

function movRow(string $task): stdClass
{
    return Fx::db()->table('tasks')->where('id', $task)->sole();
}

/**
 * Gives the cards these positions, by way of numbers nobody has, so none is taken on the way.
 *
 * @param  array<string, string>  $t
 * @param  array<string, int>  $positions  card => position
 */
function movPlace(array $t, array $positions): void
{
    foreach (array_keys($positions) as $i => $card) {
        Fx::db()->table('tasks')->where('id', $t[$card])->update(['position' => 1_000_000 + $i]);
    }
    foreach ($positions as $card => $position) {
        Fx::db()->table('tasks')->where('id', $t[$card])->update(['position' => $position]);
    }
}

it('puts a card after another one or on top, in its column, and changes nothing else', function (string $card, ?string $after, string $order) {
    $world = movWorld();
    Fx::db()->table('tasks')->update(['updated_at' => '2026-01-01 00:00:00+00']);
    $others = fn () => Fx::db()->table('tasks')->where('id', '!=', $world['t'][$card])->orderBy('id')->get()->toJson();
    $before = $others();

    $response = movMove($world, 'mem', $card, 'TODO', $after)->assertOk()->assertJsonPath('data.board_version', 2)->assertJsonPath('data.status', 'TODO');

    $row = movRow($world['t'][$card]);
    expect(movOrder($world['project']))->toBe($order)
        ->and($response->json('data.position'))->toBe($row->position)
        ->and((string) $row->updated_at)->toStartWith('2026-01-01')
        ->and($others())->toBe($before)
        ->and(Fx::db()->table('audit_logs')->where('resource_id', $world['t'][$card])->exists())->toBeFalse();
})->with([
    'down' => ['a', 'c', 'bcad'],
    'to the end' => ['a', 'd', 'bcda'],
    'up' => ['d', 'a', 'adbc'],
    'to the top' => ['c', null, 'cabd'],
])->group('auth');

it('moves a card to another column, with its status, an audit entry and a new updated_at', function () {
    $world = movWorld();
    Fx::db()->table('tasks')->update(['updated_at' => '2026-01-01 00:00:00+00']);
    $done = Fx::columnOf($world['project'], 'DONE');

    movMove($world, 'mem', 'b', 'DONE', null)->assertOk()->assertJsonPath('data.status', 'DONE')->assertJsonPath('data.column_id', $done)->assertJsonPath('data.board_version', 2);

    expect(movOrder($world['project']))->toBe('acd')
        ->and(movOrder($world['project'], 'DONE'))->toBe('bx')
        ->and((string) movRow($world['t']['b'])->updated_at)->not->toStartWith('2026-01-01');
    $audit = Fx::db()->table('audit_logs')->where('resource_id', $world['t']['b'])->sole();
    expect($audit->action)->toBe('task.moved')
        ->and(json_decode((string) $audit->old_values, true))->toEqual(['column_id' => Fx::columnOf($world['project'], 'TODO'), 'status' => 'TODO', 'column' => 'Cần làm'])
        ->and(json_decode((string) $audit->new_values, true))->toEqual(['column_id' => $done, 'status' => 'DONE', 'column' => 'Hoàn thành']);

    // Into an empty column.
    movMove($world, 'mem', 'b', 'IN_REVIEW', null)->assertOk()->assertJsonPath('data.position', 1024);
})->group('auth');

it('moves between two columns of one status', function () {
    $world = movWorld();
    $second = Fx::projectColumn($world['tenant'], $world['project'], 'Để sau', 'TODO');

    movMove($world, 'mgr', 'b', 'TODO', null, ['column_id' => $second])->assertOk()->assertJsonPath('data.column_id', $second)->assertJsonPath('data.status', 'TODO');

    expect(movOrder($world['project']))->toBe('acd')
        ->and(Fx::db()->table('audit_logs')->where('resource_id', $world['t']['b'])->value('action'))->toBe('task.moved');
})->group('auth');

it('writes nothing when the card is there already', function (string $card, ?string $after) {
    $world = movWorld();
    $before = Fx::db()->table('tasks')->orderBy('id')->get()->toJson();

    movMove($world, 'mem', $card, 'TODO', $after)->assertOk()->assertJsonPath('data.board_version', 1);

    expect(Fx::db()->table('tasks')->orderBy('id')->get()->toJson())->toBe($before);
})->with(['on top' => ['a', null], 'in the middle' => ['b', 'a'], 'at the end' => ['d', 'c'], 'after itself' => ['b', 'b']])->group('auth');

it('numbers the column again when no number is free between two cards, keeping the order and the versions', function (string $card, ?string $after, string $order, array $positions) {
    $world = movWorld();
    movPlace($world['t'], $positions);
    $gone = Fx::task($world['tenant'], $world['project'], ['title' => 'gone', 'position' => 2, 'deleted_at' => now()]);

    movMove($world, 'mem', $card, 'TODO', $after)->assertOk();

    expect(movOrder($world['project']))->toBe($order)
        ->and(movRow($world['t'][$card])->board_version)->toBe(2)
        ->and(movRow($gone)->position)->toBe(2);
    $rest = Fx::db()->table('tasks')->where('id', '!=', $world['t'][$card])->pluck('board_version')->unique()->values()->all();
    expect($rest)->toBe([1]);
})->with([
    'inside the column, down' => ['a', 'b', 'bacd'],
    'inside the column, up' => ['d', 'a', 'adbc'],
    'to the top' => ['c', null, 'cabd'],
    'from another column' => ['x', 'c', 'abcxd'],
])->with([
    'from the first number' => [['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4]],
    // Where a fresh numbering from the start would run into the numbers in use.
    'around a step' => [['a' => 1, 'b' => 1024, 'c' => 1025, 'd' => 1026]],
])->group('auth');

it('keeps the order right through many moves into the same gap', function () {
    $world = movWorld();
    $expected = ['a', 'b', 'c', 'd'];
    // Each time the last card goes right after the first: the gap behind the first halves until it is used up.
    foreach (range(1, 25) as $i) {
        $card = (string) array_pop($expected);
        array_splice($expected, 1, 0, [$card]);
        movMove($world, 'admin', $card, 'TODO', 'a')->assertOk();
        expect(movOrder($world['project']))->toBe(implode('', $expected), "move {$i}");
    }
})->group('auth');

it('counts the cards an OWN caller does not see when it finds the place, and leaves them where they are', function () {
    $world = movWorld();
    // solo sees a and c. Between them is b; right behind c is d, with no number free.
    movPlace($world['t'], ['a' => 1000, 'b' => 1001, 'c' => 2000, 'd' => 2001]);

    movMove($world, 'solo', 'a', 'TODO', 'c')->assertOk();
    expect(movOrder($world['project']))->toBe('bcad');

    // On top is on top of all of them.
    movMove($world, 'solo', 'c', 'TODO', null)->assertOk();
    expect(movOrder($world['project']))->toBe('cbad')
        ->and([movRow($world['t']['b'])->board_version, movRow($world['t']['d'])->board_version])->toBe([1, 1]);
})->group('auth', 'scope');

it('does not take a card the caller does not see as the one to put it after, nor tells it from a missing one', function () {
    $world = movWorld();
    $before = Fx::db()->table('tasks')->orderBy('id')->get()->toJson();
    $other = Fx::tenant();
    $foreign = Fx::task($other, Fx::project($other, Fx::workspace($other)));
    $deleted = Fx::task($world['tenant'], $world['project'], ['deleted_at' => now()]);

    $answers = array_map(fn (string $after) => movMove($world, 'solo', 'a', 'TODO', $after)->assertUnprocessable()->assertJsonPath('error.code', 'task_anchor_invalid')->json(), [$world['t']['b'], $foreign, $deleted, MOV_MISSING]);

    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1)
        ->and(Fx::db()->table('tasks')->whereIn('id', $world['t'])->orderBy('id')->get()->toJson())->toBe($before);
})->group('auth', 'scope', 'sec');

it('refuses a move made on an old board', function () {
    $world = movWorld();
    movMove($world, 'mgr', 'a', 'TODO', 'b')->assertOk();
    $before = Fx::db()->table('tasks')->orderBy('id')->get()->toJson();

    // Somebody else still sees a where it was.
    movMove($world, 'mem', 'a', 'DONE', null, ['board_version' => 1])->assertConflict()->assertJsonPath('error.code', 'task_move_conflict');
    // A version from the future is no better.
    movMove($world, 'mem', 'a', 'DONE', null, ['board_version' => 3])->assertConflict()->assertJsonPath('error.code', 'task_move_conflict');
    // The card to put it after is in another column by now.
    movMove($world, 'mem', 'a', 'TODO', 'x')->assertConflict()->assertJsonPath('error.code', 'task_move_conflict');
    expect(Fx::db()->table('tasks')->orderBy('id')->get()->toJson())->toBe($before);

    // Another field changed in between is no conflict.
    Http::send('PATCH', "/api/v1/tasks/{$world['t']['c']}", ['Authorization' => 'Bearer '.$world['tokens']['mgr'], 'X-Tenant-ID' => $world['tenant']], ['title' => 'C'])->assertOk();
    movMove($world, 'mem', 'c', 'DONE', null, ['board_version' => 1])->assertOk();
})->group('auth');

it('refuses a column that is not of the project of the task', function () {
    $world = movWorld();
    $elsewhere = Fx::project($world['tenant'], Fx::workspace($world['tenant'], 'WS-2'), 'Q');
    $other = Fx::tenant();
    $foreign = Fx::project($other, Fx::workspace($other));

    foreach ([Fx::columnOf($elsewhere, 'TODO'), Fx::columnOf($foreign, 'TODO'), MOV_MISSING] as $column) {
        movMove($world, 'admin', 'a', 'TODO', null, ['column_id' => $column])->assertUnprocessable()->assertJsonPath('error.code', 'task_column_invalid');
    }
    // Nor a card of another project to put it after, even seen.
    movMove($world, 'admin', 'a', 'TODO', Fx::task($world['tenant'], $elsewhere))->assertConflict()->assertJsonPath('error.code', 'task_move_conflict');
    expect(movOrder($world['project']))->toBe('abcd');
})->group('auth', 'tenant');

it('moves a card only for who may change the task', function (string $who, string $card, int $status) {
    $world = movWorld();

    movMove($world, $who, $card, 'DONE', null)->assertStatus($status);

    expect(movOrder($world['project'], 'DONE'))->toBe($status === 200 ? $card.'x' : 'x');
})->with([
    'MANAGER' => ['mgr', 'a', 200],
    'MEMBER, a task of another' => ['mem', 'a', 200],
    'TENANT' => ['admin', 'a', 200],
    'OWN, their task' => ['solo', 'a', 200],
    'OWN, a task of another' => ['solo', 'b', 403],
    'VIEWER' => ['vie', 'a', 403],
    'outside the project' => ['out', 'a', 403],
    'without task.update' => ['look', 'a', 403],
])->group('auth', 'scope', 'rbac');

it('answers 409 in an archived project and 404 for a task that is gone', function () {
    $archived = movWorld('ARCHIVED');
    movMove($archived, 'admin', 'a', 'DONE', null)->assertConflict()->assertJsonPath('error.code', 'project_archived');
    expect(movOrder($archived['project']))->toBe('abcd');

    $world = movWorld();
    Fx::db()->table('tasks')->where('id', $world['t']['a'])->update(['deleted_at' => now()]);
    movMove($world, 'admin', 'a', 'DONE', null)->assertNotFound();
})->group('auth');

it('refuses bad input', function (array $body, string $field) {
    $world = movWorld();
    $send = array_filter($body + ['column_id' => Fx::columnOf($world['project'], 'DONE'), 'after_task_id' => null, 'board_version' => 1], fn ($value) => $value !== 'LEFT OUT');

    $response = Http::send('POST', "/api/v1/tasks/{$world['t']['a']}/move", ['Authorization' => 'Bearer '.$world['tokens']['admin'], 'X-Tenant-ID' => $world['tenant']], $send)
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    expect(array_keys((array) $response->json('error.details.fields')))->toBe([$field]);
})->with([
    'no column' => [['column_id' => 'LEFT OUT'], 'column_id'],
    'a column that is no id' => [['column_id' => 'DONE'], 'column_id'],
    'nothing said about the place' => [['after_task_id' => 'LEFT OUT'], 'after_task_id'],
    'a card that is no id' => [['after_task_id' => 'top'], 'after_task_id'],
    'no version' => [['board_version' => 'LEFT OUT'], 'board_version'],
    'a version that is no number' => [['board_version' => 'x'], 'board_version'],
])->group('auth');

it('lists the cards of a column in the order of the board, within the scope, through an index', function () {
    $world = movWorld();
    movMove($world, 'mgr', 'd', 'TODO', null)->assertOk();
    $query = '/api/v1/tasks?filter[project_id]='.$world['project'].'&filter[column_id]='.Fx::columnOf($world['project'], 'TODO').'&sort=position';
    $list = fn (string $who, string $uri) => Http::send('GET', $uri, ['Authorization' => 'Bearer '.$world['tokens'][$who], 'X-Tenant-ID' => $world['tenant']]);
    $log = [];
    DB::listen(function (QueryExecuted $executed) use (&$log) {
        if (str_contains($executed->sql, 'from "tasks"') && str_contains($executed->sql, 'limit')) {
            $log[] = [$executed->sql, $executed->bindings];
        }
    });

    expect($list('mem', $query)->assertOk()->json('data.*.title'))->toBe(['d', 'a', 'b', 'c'])
        ->and($list('mem', str_replace('sort=position', 'sort=-position', $query))->assertOk()->json('data.*.title'))->toBe(['c', 'b', 'a', 'd'])
        ->and($list('solo', $query)->assertOk()->json('data.*.title'))->toBe(['a', 'c'])
        ->and($list('out', $query)->assertOk()->json('data'))->toBe([]);
    $list('mem', '/api/v1/tasks?filter[column_id]=TODO')->assertUnprocessable();

    [$sql, $bindings] = $log[0];
    $plan = Fx::asTenant($world['tenant'], function ($db) use ($sql, $bindings): string {
        $db->statement('set local enable_seqscan = off');

        return implode("\n", array_map(fn ($row) => (string) ((array) $row)['QUERY PLAN'], $db->select('explain '.$sql, $bindings)));
    });
    expect($plan)->toMatch('/uq_tasks_board_position|idx_tasks_column/');
})->group('auth', 'scope');
