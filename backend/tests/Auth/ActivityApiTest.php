<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-07, step 7.3: the activities of a task and of a project, over HTTP. The rows are made by hand, so what must be
// seen is typed in; that the actions write them is ActivityLogTest.

/**
 * Project P of one workspace with the tasks mine (made by solo), theirs, gone (deleted, made by solo) and lost (deleted,
 * of somebody else). People: tenant (every view at TENANT) in nothing; mem (PARTICIPANT) MEMBER of P; solo (task.view OWN)
 * MEMBER of P; bare (project.view only) MEMBER of P; out (PARTICIPANT) in nothing.
 *
 * @return array{tenant: string, p: string, ws: string, t: array<string, string>, who: array<string, array{user: string, token: string, name: string}>}
 */
function avWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant, 'alpha');
    $p = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    $who = [];
    $grants = [
        'tenant' => ['task.view' => 'TENANT', 'project.view' => 'TENANT'],
        'mem' => ['task.view' => 'PARTICIPANT', 'project.view' => 'PARTICIPANT'],
        'solo' => ['task.view' => 'OWN', 'project.view' => 'PARTICIPANT'],
        'bare' => ['project.view' => 'PARTICIPANT'],
        'out' => ['task.view' => 'PARTICIPANT', 'project.view' => 'PARTICIPANT'],
    ];
    foreach ($grants as $name => $held) {
        $user = ScopeFixtures::person($tenant, null, $held);
        Fx::db()->table('users')->where('id', $user->id)->update(['full_name' => ucfirst($name).' Person']);
        $who[$name] = ['user' => (string) $user->id, 'token' => ScopeFixtures::token($user), 'name' => ucfirst($name).' Person'];
        if (in_array($name, ['mem', 'solo', 'bare'], true)) {
            Fx::projectMember($tenant, $p, (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id'), 'MEMBER');
        }
    }
    $mine = ['created_by' => $who['solo']['user']];
    $t = [
        'mine' => Fx::task($tenant, $p, $mine),
        'theirs' => Fx::task($tenant, $p, ['created_by' => $who['mem']['user']]),
        'gone' => Fx::task($tenant, $p, $mine + ['deleted_at' => now()]),
        'lost' => Fx::task($tenant, $p, ['created_by' => $who['mem']['user'], 'deleted_at' => now()]),
    ];

    return compact('tenant', 'p', 'ws', 't', 'who');
}

/**
 * @param  array{tenant: string, who: array<string, array{token: string}>}  $w
 * @return TestResponse<Response>
 */
function avGet(array $w, string $who, string $uri): TestResponse
{
    return Http::send('GET', '/api/v1/'.$uri, ['Authorization' => 'Bearer '.$w['who'][$who]['token'], 'X-Tenant-ID' => $w['tenant']]);
}

/**
 * A row "n" seconds after the start of 2026-12-01; returns its id.
 *
 * @param  array{tenant: string, p: string}  $w
 * @param  array<string, mixed>  $columns
 */
function avRow(array $w, int $n, array $columns = []): string
{
    return Fx::activity($w['tenant'], $w['p'], $columns + ['occurred_at' => Carbon::parse('2026-12-01 00:00:00', 'UTC')->addSeconds($n)->format('Y-m-d H:i:s.uP')]);
}

/**
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function avIds(TestResponse $response): array
{
    return array_column((array) $response->assertOk()->json('data'), 'id');
}

/**
 * One row of each kind, oldest first: of the project, of each task, a comment on mine and on theirs, a comment on the
 * project, and a part of the first row on theirs.
 *
 * @param  array{tenant: string, p: string, t: array<string, string>}  $w
 * @return array<string, string>
 */
function avRows(array $w): array
{
    $rows = ['project' => avRow($w, 1)];
    $n = 2;
    foreach ($w['t'] as $name => $task) {
        $rows[$name] = avRow($w, $n++, ['task_id' => $task, 'action' => 'task.updated', 'subject_type' => 'task', 'subject_id' => $task]);
    }
    foreach (['comment mine' => $w['t']['mine'], 'comment theirs' => $w['t']['theirs'], 'comment project' => null] as $name => $task) {
        $rows[$name] = avRow($w, $n++, ['task_id' => $task, 'action' => 'comment.created', 'subject_type' => 'comment', 'subject_id' => (string) Str::uuid()]);
    }
    $rows['part'] = avRow($w, $n, ['task_id' => $w['t']['theirs'], 'batch_id' => $rows['project'], 'action' => 'task.updated', 'subject_type' => 'task', 'subject_id' => $w['t']['theirs']]);

    return $rows;
}

it('shows in the timeline of a project the rows of the tasks the caller sees, newest first, without the parts', function (string $who, array $seen) {
    $w = avWorld();
    $rows = avRows($w);

    $ids = avIds(avGet($w, $who, "projects/{$w['p']}/activities"));

    expect($ids)->toBe(array_map(fn (string $name): string => $rows[$name], $seen));
})->with([
    'TENANT sees every task' => ['tenant', ['comment project', 'comment theirs', 'comment mine', 'lost', 'gone', 'theirs', 'mine', 'project']],
    'PARTICIPANT in the project' => ['mem', ['comment project', 'comment theirs', 'comment mine', 'lost', 'gone', 'theirs', 'mine', 'project']],
    'OWN: own tasks, deleted ones too' => ['solo', ['comment project', 'comment mine', 'gone', 'mine', 'project']],
    'no task.view: no task at all' => ['bare', ['comment project', 'project']],
])->group('auth', 'scope', 'sec');

it('shows in the timeline of a task everything about it, parts and comments too', function () {
    $w = avWorld();
    $rows = avRows($w);

    expect(avIds(avGet($w, 'mem', "tasks/{$w['t']['theirs']}/activities")))->toBe([$rows['part'], $rows['comment theirs'], $rows['theirs']])
        ->and(avIds(avGet($w, 'solo', "tasks/{$w['t']['mine']}/activities")))->toBe([$rows['comment mine'], $rows['mine']]);
})->group('auth', 'scope');

it('refuses who does not see the task or the project, and knows nothing of deleted or foreign ones', function () {
    $w = avWorld();
    $other = avWorld();
    $p = "projects/{$w['p']}/activities";

    avGet($w, 'out', $p)->assertForbidden();
    avGet($w, 'out', "tasks/{$w['t']['mine']}/activities")->assertForbidden();
    avGet($w, 'solo', "tasks/{$w['t']['theirs']}/activities")->assertForbidden();
    avGet($w, 'bare', "tasks/{$w['t']['theirs']}/activities")->assertForbidden();
    avGet($w, 'tenant', "tasks/{$w['t']['gone']}/activities")->assertNotFound();
    avGet($w, 'tenant', "projects/{$other['p']}/activities")->assertNotFound();
    avGet($w, 'tenant', "tasks/{$other['t']['mine']}/activities")->assertNotFound();
    Http::send('GET', '/api/v1/'.$p, ['X-Tenant-ID' => $w['tenant']])->assertUnauthorized();

    Fx::db()->table('projects')->where('id', $w['p'])->update(['status' => 'ARCHIVED', 'status_before_archive' => 'ACTIVE']);
    avGet($w, 'mem', $p)->assertOk();
    Fx::db()->table('projects')->where('id', $w['p'])->update(['deleted_at' => now()]);
    avGet($w, 'tenant', $p)->assertNotFound();
})->group('auth', 'tenant', 'sec');

it('shows who, what and the people the values name, and null where nobody was', function () {
    $w = avWorld();
    $mem = $w['who']['mem'];
    $solo = $w['who']['solo'];
    $column = (string) Str::uuid();
    avRow($w, 1, ['action' => 'project_column.created', 'subject_type' => 'project_column', 'subject_id' => $column, 'new_values' => '{"name": "Chờ"}']);
    $given = avRow($w, 2, [
        'task_id' => $w['t']['mine'], 'action' => 'task.updated', 'subject_type' => 'task', 'subject_id' => $w['t']['mine'], 'actor_id' => $mem['user'],
        // An id as someone typed it, and one of nobody.
        'old_values' => json_encode(['assignee_id' => strtoupper($mem['user'])]),
        'new_values' => json_encode(['assignee_id' => $solo['user'], 'user_id' => (string) Str::uuid(), 'created_by' => null]),
    ]);

    [$task, $made] = avGet($w, 'tenant', "projects/{$w['p']}/activities")->assertOk()->json('data');

    expect($task['id'])->toBe($given)
        ->and($task['subject'])->toBe(['type' => 'task', 'id' => $w['t']['mine']])
        ->and($task['actor'])->toBe(['id' => $mem['user'], 'full_name' => 'Mem Person'])
        ->and($task['people'])->toEqualCanonicalizing([['id' => $mem['user'], 'full_name' => 'Mem Person'], ['id' => $solo['user'], 'full_name' => 'Solo Person']])
        // In the values as in people.
        ->and($task['old']['assignee_id'])->toBe($mem['user'])
        ->and($task['occurred_at'])->toBe('2026-12-01T00:00:02+00:00')
        ->and($made['subject'])->toBe(['type' => 'column', 'id' => $column])
        ->and([$made['task_id'], $made['actor'], $made['old'], $made['new'], $made['people']])->toBe([null, null, null, ['name' => 'Chờ'], []]);
})->group('auth');

it('names the task of each row, also a deleted one, and none for what was done to the project', function () {
    $w = avWorld();
    $rows = avRows($w);
    Fx::db()->table('tasks')->where('id', $w['t']['gone'])->update(['title' => 'Removed since']);
    $tasks = Fx::db()->table('tasks')->whereIn('id', $w['t'])->get(['id', 'code', 'title'])->keyBy('id');
    $named = fn (string $name): array => (array) $tasks[$w['t'][$name]];

    $shown = array_column((array) avGet($w, 'solo', "projects/{$w['p']}/activities")->assertOk()->json('data'), 'task', 'id');

    expect($shown)->toBe([
        $rows['comment project'] => null,
        $rows['comment mine'] => $named('mine'),
        $rows['gone'] => $named('gone'),
        $rows['mine'] => $named('mine'),
        $rows['project'] => null,
    ])
        ->and($named('gone')['title'])->toBe('Removed since')
        ->and(avGet($w, 'mem', "tasks/{$w['t']['theirs']}/activities")->json('data.*.task.title'))->toBe(array_fill(0, 3, $named('theirs')['title']));
})->group('scope');

it('narrows by the kind of subject', function () {
    $w = avWorld();
    $rows = avRows($w);
    $label = avRow($w, 90, ['action' => 'project_label.created', 'subject_type' => 'project_label', 'subject_id' => (string) Str::uuid()]);
    $of = fn (string $uri, string $subject) => avIds(avGet($w, 'solo', $uri.'?filter[subject]='.$subject));
    $p = "projects/{$w['p']}/activities";

    expect($of($p, 'label'))->toBe([$label])
        ->and($of($p, 'comment'))->toBe([$rows['comment project'], $rows['comment mine']])
        ->and($of($p, 'task'))->toBe([$rows['gone'], $rows['mine']])
        ->and($of($p, 'sprint'))->toBe([])
        ->and($of("tasks/{$w['t']['mine']}/activities", 'task'))->toBe([$rows['mine']]);
})->group('auth');

it('reads on with the cursor, through rows of the same time, without a row skipped or twice', function () {
    $w = avWorld();
    // Seven rows of one instant, and one before and after it.
    $same = array_map(fn () => avRow($w, 5), range(1, 7));
    rsort($same);
    $expected = [avRow($w, 9), ...$same, avRow($w, 1)];
    $p = "projects/{$w['p']}/activities";

    $seen = [];
    $cursor = null;
    $pages = 0;
    do {
        $response = avGet($w, 'tenant', $p.'?per_page=2'.($cursor === null ? '' : '&cursor='.$cursor));
        array_push($seen, ...avIds($response));
        $cursor = $response->json('meta.next_cursor');
        // What is written while somebody reads on does not move the pages.
        avRow($w, 20 + $pages);
    } while ($cursor !== null && ++$pages < 20);

    expect($seen)->toBe($expected)->and($pages)->toBe(4)->and($response->json('meta.per_page'))->toBe(2);
})->group('auth');

it('keeps microseconds in the cursor', function () {
    $w = avWorld();
    $ids = array_map(fn (string $micro) => Fx::activity($w['tenant'], $w['p'], ['occurred_at' => "2026-12-01 00:00:00.{$micro}+00"]), ['000002', '000001', '000000']);
    $p = "projects/{$w['p']}/activities?per_page=1";

    $first = avGet($w, 'tenant', $p);
    $second = avGet($w, 'tenant', $p.'&cursor='.$first->json('meta.next_cursor'));
    $third = avGet($w, 'tenant', $p.'&cursor='.$second->json('meta.next_cursor'));

    expect([...avIds($first), ...avIds($second), ...avIds($third)])->toBe($ids)->and($third->json('meta.next_cursor'))->toBeNull();
})->group('auth');

it('answers 422 to a cursor it did not give, and to sort, page and unknown filters', function (string $query, string $field) {
    $w = avWorld();
    avRow($w, 1);

    avGet($w, 'tenant', "projects/{$w['p']}/activities?{$query}")->assertUnprocessable()->assertJsonValidationErrorFor($field, 'error.details.fields');
})->with(function () {
    $cursor = fn (string $text) => ['cursor='.rtrim(strtr(base64_encode($text), '+/', '-_'), '='), 'cursor'];
    $id = '0198a1c2-0000-7000-8000-0000000000fe';

    return [
        'empty' => ['cursor=', 'cursor'],
        'not base64' => ['cursor=%21%21', 'cursor'],
        'an array' => ['cursor[]=a', 'cursor'],
        'very long' => ['cursor='.str_repeat('a', 300), 'cursor'],
        'other text' => $cursor('page two'),
        'no id' => $cursor('2026-12-01 00:00:00.000000+00:00'),
        'no time' => $cursor('|'.$id),
        'month 13' => $cursor('2026-13-01 00:00:00.000000+00:00|'.$id),
        'day 30 of February' => $cursor('2026-02-30 00:00:00.000000+00:00|'.$id),
        'year 0000' => $cursor('0000-01-01 00:00:00.000000+00:00|'.$id),
        'a condition in place of the id' => $cursor("2026-12-01 00:00:00.000000+00:00|x' or '1'='1"),
        'a line after it' => $cursor('2026-12-01 00:00:00.000000+00:00|'.$id."\n"),
        'sort' => ['sort=occurred_at', 'sort'],
        'page' => ['page=2', 'page'],
        'per_page 0' => ['per_page=0', 'per_page'],
        'unknown filter' => ['filter[action]=task.moved', 'filter'],
        'unknown subject' => ['filter[subject]=project_column', 'filter.subject'],
        'subject as a list' => ['filter[subject][]=task', 'filter.subject'],
    ];
})->group('auth', 'sec');

it('reads a page in the same number of statements, however many rows, actors and people named', function () {
    $w = avWorld();
    $users = array_column($w['who'], 'user');
    $count = function () use ($w): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        avGet($w, 'solo', "projects/{$w['p']}/activities?per_page=100")->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // Sanctum writes last_used_at once a second.
    Carbon::setTestNow(now());
    try {
        avRow($w, 1, ['actor_id' => $users[0], 'task_id' => $w['t']['mine'], 'new_values' => json_encode(['assignee_id' => $users[1]])]);
        $count();
        $one = $count();
        for ($i = 2; $i <= 40; $i++) {
            avRow($w, $i, ['actor_id' => $users[$i % 5], 'task_id' => $w['t'][$i % 2 === 0 ? 'mine' : 'gone'], 'new_values' => json_encode(['assignee_id' => $users[($i + 1) % 5]])]);
        }
        $names = 0;
        DB::listen(function (QueryExecuted $query) use (&$names): void {
            $names += str_contains($query->sql, 'from "users"') && str_contains($query->sql, '"full_name"') ? 1 : 0;
        });
        $many = $count();
    } finally {
        Carbon::setTestNow();
    }

    expect($many)->toBe($one)->and($names)->toBeLessThanOrEqual(1);
})->group('auth', 'perf');
