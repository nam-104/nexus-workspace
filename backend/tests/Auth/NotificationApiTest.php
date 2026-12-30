<?php

use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-10, step 10.3: the API of the notifications of the caller, over HTTP as people with a phone token.

/**
 * Project P with task T (made by boss, who is in nothing). "me" is a MEMBER of P who sees all of it.
 *
 * @param  array<string, string>  $grants
 * @return array{tenant: string, ws: string, p: string, t: string, boss: string, me: array{id: string, tu: string, headers: array<string, string>}}
 */
function naWorld(array $grants = ['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT']): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    $p = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    $boss = Fx::user();
    Fx::membership($tenant, $boss);
    Fx::db()->table('users')->where('id', $boss)->update(['full_name' => 'Boss']);
    $t = Fx::task($tenant, $p, ['created_by' => $boss]);
    $me = naPerson($tenant, $p, $grants);

    return compact('tenant', 'ws', 'p', 't', 'boss', 'me');
}

/**
 * @param  array<string, string>  $grants
 * @return array{id: string, tu: string, headers: array<string, string>}
 */
function naPerson(string $tenant, ?string $project, array $grants): array
{
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    if ($project !== null) {
        Fx::projectMember($tenant, $project, $tu, 'MEMBER');
    }

    return ['id' => (string) $user->id, 'tu' => $tu, 'headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($user), 'X-Tenant-ID' => $tenant]];
}

/**
 * @param  array{headers: array<string, string>}  $as
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function naCall(array $as, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, '/api/v1/'.$uri, $as['headers'], $body);
}

/**
 * The ids the caller finds in the list; the unread count must say the same of the unread ones.
 *
 * @param  array{headers: array<string, string>}  $as
 * @return list<string>
 */
function naSeen(array $as): array
{
    $list = naCall($as, 'GET', 'notifications?per_page=100')->assertOk();
    $unread = naCall($as, 'GET', 'notifications?per_page=100&filter[unread]=true')->assertOk()->json('data.*.id');
    expect($unread)->toBe(array_column(array_filter($list->json('data'), fn (array $n): bool => $n['read_at'] === null), 'id'))
        ->and(naCall($as, 'GET', 'notifications/unread-count')->assertOk()->json('data'))->toBe(['count' => count($unread)]);

    return $list->json('data.*.id');
}

/** @param  array{headers: array<string, string>}  $as */
function naChosen(array $as): mixed
{
    return naCall($as, 'GET', 'notification-preferences')->assertOk()->json('data');
}

it('shows what each is about, newest first, with the names as they are now', function () {
    $w = naWorld();
    $onTask = Fx::comment($w['tenant'], $w['p'], ['task_id' => $w['t'], 'body' => 'Bí mật']);
    $onProject = Fx::comment($w['tenant'], $w['p'], ['body' => 'Bí mật']);
    $make = fn (int $minute, array $columns): string => Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['created_at' => "2026-12-30 08:0{$minute}:00+00", ...$columns]);
    $assigned = $make(1, ['task_id' => $w['t'], 'actor_id' => $w['boss']]);
    $mentioned = $make(2, ['type' => 'comment_mentioned', 'task_id' => $w['t'], 'comment_id' => $onTask, 'actor_id' => $w['boss'], 'read_at' => '2026-12-30 09:00:00+00']);
    $inProject = $make(3, ['type' => 'comment_mentioned', 'comment_id' => $onProject]);
    $due = $make(4, ['type' => 'task_due', 'task_id' => $w['t'], 'due_date' => '2026-12-31']);
    Fx::db()->table('tasks')->where('id', $w['t'])->update(['title' => 'New title']);
    Fx::db()->table('projects')->where('id', $w['p'])->update(['name' => 'New name']);

    $code = (string) Fx::db()->table('tasks')->where('id', $w['t'])->value('code');
    $task = ['id' => $w['t'], 'code' => $code, 'title' => 'New title'];
    $boss = ['id' => $w['boss'], 'full_name' => 'Boss'];
    $row = fn (string $id, string $type, int $minute, array $more): array => [
        'id' => $id, 'type' => $type, 'project_id' => $w['p'], 'project' => null, 'task' => $task, 'comment_id' => null, 'due_date' => null, 'actor' => null,
        'read_at' => null, 'created_at' => "2026-12-30T08:0{$minute}:00+00:00", ...$more,
    ];
    $response = naCall($w['me'], 'GET', 'notifications')->assertOk();
    expect($response->json())->toBe([
        'data' => [
            $row($due, 'task_due', 4, ['due_date' => '2026-12-31']),
            $row($inProject, 'comment_mentioned', 3, ['project' => ['id' => $w['p'], 'code' => 'P', 'name' => 'New name'], 'task' => null, 'comment_id' => $onProject]),
            $row($mentioned, 'comment_mentioned', 2, ['comment_id' => $onTask, 'actor' => $boss, 'read_at' => '2026-12-30T09:00:00+00:00']),
            $row($assigned, 'task_assigned', 1, ['actor' => $boss]),
        ],
        'meta' => ['per_page' => 20, 'next_cursor' => null],
    ])->and((string) $response->getContent())->not->toContain('Bí mật');
    expect(naSeen($w['me']))->toBe([$due, $inProject, $mentioned, $assigned]);
})->group('auth');

it('shows, counts and marks only the caller\'s own, and only those meant for the app', function () {
    $w = naWorld();
    $other = naPerson($w['tenant'], $w['p'], ['project.view' => 'TENANT', 'task.view' => 'TENANT']);
    $mine = Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['task_id' => $w['t']]);
    $byEmail = Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['task_id' => $w['t'], 'in_app' => false]);
    $theirs = Fx::notification($w['tenant'], $other['tu'], $w['p'], ['task_id' => $w['t']]);

    expect(naSeen($w['me']))->toBe([$mine])->and(naSeen($other))->toBe([$theirs]);
    foreach ([$theirs, $byEmail, '0198a1c2-0000-7000-8000-0000000000fe'] as $id) {
        naCall($w['me'], 'POST', "notifications/{$id}/read")->assertNotFound();
    }
    naCall($w['me'], 'POST', 'notifications/read-all')->assertNoContent();
    expect(Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->whereNotNull('read_at')->pluck('id')->all())->toBe([$mine]);
})->group('auth', 'sec');

it('marks one as read once, and all of them on every page', function () {
    $w = naWorld();
    [$first, $second, $third] = array_map(fn (int $i): string => Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['task_id' => $w['t'], 'created_at' => "2026-12-30 08:00:0{$i}+00"]), [1, 2, 3]);
    $readAt = fn (string $id) => Fx::db()->table('notifications')->where('id', $id)->value('read_at');

    naCall($w['me'], 'POST', "notifications/{$second}/read")->assertNoContent();
    expect($readAt($second))->not->toBeNull()->and($readAt($first))->toBeNull()->and($readAt($third))->toBeNull()
        ->and(naCall($w['me'], 'GET', 'notifications/unread-count')->json('data.count'))->toBe(2);

    // Long ago, as the time is written in whole seconds.
    Fx::db()->table('notifications')->where('id', $second)->update(['read_at' => '2026-12-30 09:00:00+00']);
    $since = $readAt($second);
    naCall($w['me'], 'POST', "notifications/{$second}/read")->assertNoContent();
    expect($readAt($second))->toBe($since);
    naCall($w['me'], 'POST', 'notifications/read-all')->assertNoContent();
    expect($readAt($second))->toBe($since)->and($readAt($first))->not->toBeNull()->and($readAt($third))->not->toBeNull()
        ->and(naCall($w['me'], 'GET', 'notifications?filter[unread]=true')->assertOk()->json('data'))->toBe([])
        ->and(naSeen($w['me']))->toBe([$third, $second, $first]);
})->group('auth');

it('shows exactly those whose place the caller can open, and marks no other', function (array $grants, ?Closure $change, bool $task, bool $project) {
    $w = naWorld($grants);
    $on = [
        'tasks' => Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['task_id' => $w['t']]),
        'projects' => Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['type' => 'comment_mentioned', 'comment_id' => Fx::comment($w['tenant'], $w['p'])]),
    ];
    if ($change !== null) {
        $change($w);
    }

    // What the API itself says of the place, so that the two cannot part.
    $opens = array_map(fn (string $kind, string $id): bool => naCall($w['me'], 'GET', "{$kind}/{$id}")->getStatusCode() === 200, ['tasks', 'projects'], [$w['t'], $w['p']]);
    $seen = naSeen($w['me']);
    expect([in_array($on['tasks'], $seen, true), in_array($on['projects'], $seen, true)])->toBe([$task, $project])->and($opens)->toBe([$task, $project]);

    naCall($w['me'], 'POST', "notifications/{$on['tasks']}/read")->assertStatus($task ? 204 : 404);
    naCall($w['me'], 'POST', 'notifications/read-all')->assertNoContent();
    $read = fn (string $kind): bool => Fx::db()->table('notifications')->where('id', $on[$kind])->value('read_at') !== null;
    expect([$read('tasks'), $read('projects')])->toBe([$task, $project]);
})->with([
    'member' => [['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT'], null, true, true],
    'only tasks' => [['task.view' => 'PARTICIPANT'], null, true, false],
    'only projects' => [['project.view' => 'PARTICIPANT'], null, false, true],
    'nothing' => [[], null, false, false],
    'own tasks, not this' => [['project.view' => 'PARTICIPANT', 'task.view' => 'OWN'], null, false, true],
    'own tasks, has it' => [['task.view' => 'OWN'], fn (array $w) => Fx::db()->table('tasks')->where('id', $w['t'])->update(['assignee_tenant_user_id' => $w['me']['tu']]), true, false],
    'left the project' => [['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT'], fn (array $w) => Fx::db()->table('project_members')->where('project_id', $w['p'])->delete(), false, false],
    'left it, owns the workspace' => [['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT'], function (array $w) {
        Fx::db()->table('project_members')->where('project_id', $w['p'])->delete();
        Fx::workspaceMember($w['tenant'], $w['ws'], $w['me']['tu'], 'OWNER');
    }, true, true],
    'left it, sees the tenant' => [['project.view' => 'TENANT', 'task.view' => 'TENANT'], fn (array $w) => Fx::db()->table('project_members')->where('project_id', $w['p'])->delete(), true, true],
    'task deleted' => [['project.view' => 'TENANT', 'task.view' => 'TENANT'], fn (array $w) => Fx::db()->table('tasks')->where('id', $w['t'])->update(['deleted_at' => now()]), false, true],
    'project deleted' => [['project.view' => 'TENANT', 'task.view' => 'TENANT'], fn (array $w) => Fx::db()->table('projects')->where('id', $w['p'])->update(['deleted_at' => now()]), false, false],
    'project archived' => [['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT'], fn (array $w) => Fx::db()->table('projects')->where('id', $w['p'])->update(['status' => 'ARCHIVED', 'status_before_archive' => 'ACTIVE']), true, true],
])->group('auth', 'scope', 'sec');

it('leaves out a mention whose comment is deleted, on a task and on a project', function () {
    $w = naWorld();
    $ids = [];
    foreach ([$w['t'], null] as $task) {
        foreach ([null, now()] as $deleted) {
            $comment = Fx::comment($w['tenant'], $w['p'], ['task_id' => $task, 'deleted_at' => $deleted]);
            $ids[] = Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['type' => 'comment_mentioned', 'task_id' => $task, 'comment_id' => $comment]);
        }
    }

    expect(naSeen($w['me']))->toBe([$ids[2], $ids[0]]);
    naCall($w['me'], 'POST', "notifications/{$ids[1]}/read")->assertNotFound();
})->group('auth');

it('gives whole pages although some in between are not for the caller to see', function () {
    $w = naWorld();
    $hidden = Fx::project($w['tenant'], $w['ws'], 'HIDDEN', 'ACTIVE');
    $hiddenTask = Fx::task($w['tenant'], $hidden);
    $want = [];
    for ($i = 0; $i < 12; $i++) {
        $seen = $i % 3 === 0;
        // Three at the same moment, so the id has to order them.
        $id = Fx::notification($w['tenant'], $w['me']['tu'], $seen ? $w['p'] : $hidden, ['task_id' => $seen ? $w['t'] : $hiddenTask, 'created_at' => $i < 9 ? '2026-12-30 08:00:00.123456+00' : '2026-12-30 08:00:01+00']);
        if ($seen) {
            $want[] = $id;
        }
    }
    $got = [];
    $sizes = [];
    $cursor = null;
    do {
        $page = naCall($w['me'], 'GET', 'notifications?per_page=2'.($cursor === null ? '' : "&cursor={$cursor}"))->assertOk();
        $got = [...$got, ...$page->json('data.*.id')];
        $sizes[] = count($page->json('data'));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    $newest = array_pop($want);
    rsort($want);
    expect($got)->toBe([$newest, ...$want])->and($sizes)->toBe([2, 2]);
})->group('auth', 'scope');

it('refuses what the list does not take', function (string $query) {
    naCall(naWorld()['me'], 'GET', 'notifications?'.$query)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
})->with(['filter[unread]=1', 'filter[unread]=false', 'filter[unread]=', 'filter[unread][]=true', 'filter[type]=task_due', 'filter=x', 'sort=created_at', 'page=2', 'cursor=x', 'per_page=0'])->group('auth');

it('keeps what each person chose, in each workspace apart', function () {
    $w = naWorld();
    $other = naPerson($w['tenant'], null, []);
    $all = fn (array $off = []): array => array_map(fn (string $type): array => ['type' => $type, 'in_app' => ! in_array("{$type}.in_app", $off, true), 'by_email' => ! in_array("{$type}.by_email", $off, true)], ['task_assigned', 'comment_mentioned', 'task_due']);
    $set = fn (array $body) => naCall($w['me'], 'PATCH', 'notification-preferences', $body)->assertOk()->json('data');
    expect(naChosen($w['me']))->toBe($all());

    // Only what is sent changes.
    expect($set(['type' => 'task_due', 'by_email' => false]))->toBe($all(['task_due.by_email']))
        ->and($set(['type' => 'task_due', 'in_app' => false]))->toBe($all(['task_due.by_email', 'task_due.in_app']))
        ->and($set(['type' => 'task_assigned', 'in_app' => false, 'by_email' => true]))->toBe($all(['task_due.by_email', 'task_due.in_app', 'task_assigned.in_app']))
        ->and($set(['type' => 'task_due', 'by_email' => true]))->toBe($all(['task_due.in_app', 'task_assigned.in_app']))
        ->and(naChosen($w['me']))->toBe($all(['task_due.in_app', 'task_assigned.in_app']))
        ->and(naChosen($other))->toBe($all());

    $elsewhere = Fx::tenant();
    Fx::membership($elsewhere, $w['me']['id']);
    expect(naChosen(['headers' => ['X-Tenant-ID' => $elsewhere] + $w['me']['headers']]))->toBe($all());
})->group('auth', 'tenant');

it('refuses a choice that says nothing or of nothing', function (array $body, string $field) {
    $w = naWorld();
    naCall($w['me'], 'PATCH', 'notification-preferences', $body)->assertUnprocessable()->assertJsonStructure(['error' => ['details' => ['fields' => [$field]]]]);
    expect(Fx::db()->table('notification_preferences')->where('tenant_id', $w['tenant'])->count())->toBe(0);
})->with([
    'no type' => [['in_app' => true], 'type'],
    'unknown type' => [['type' => 'task_moved', 'in_app' => true], 'type'],
    'a list of types' => [['type' => ['task_due'], 'in_app' => true], 'type'],
    'no channel' => [['type' => 'task_due'], 'in_app'],
    'null' => [['type' => 'task_due', 'in_app' => null], 'in_app'],
    'null with the other' => [['type' => 'task_due', 'in_app' => null, 'by_email' => true], 'in_app'],
    'a word' => [['type' => 'task_due', 'by_email' => 'maybe'], 'by_email'],
])->group('auth');

it('is for people of the workspace only', function (string $method, string $uri) {
    $w = naWorld();
    $body = $method === 'PATCH' ? ['type' => 'task_due', 'in_app' => false] : [];
    $secret = 'nt-'.bin2hex(random_bytes(20));
    $token = Fx::integrationToken($w['tenant'], secret: $secret);
    $uri = str_replace('{id}', Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['task_id' => $w['t']]), $uri);
    $elsewhere = Fx::tenant();

    naCall(['headers' => ['X-Tenant-ID' => $w['tenant']]], $method, $uri, $body)->assertUnauthorized();
    naCall(['headers' => ['Authorization' => "Bearer {$token}|{$secret}", 'X-Tenant-ID' => $w['tenant']]], $method, $uri, $body)->assertForbidden();
    naCall(['headers' => ['X-Tenant-ID' => $elsewhere] + $w['me']['headers']], $method, $uri, $body)->assertForbidden();
    expect(Fx::db()->table('notifications')->whereNotNull('read_at')->where('tenant_id', $w['tenant'])->count())->toBe(0);
})->with([['GET', 'notifications'], ['GET', 'notifications/unread-count'], ['POST', 'notifications/read-all'], ['POST', 'notifications/{id}/read'], ['GET', 'notification-preferences'], ['PATCH', 'notification-preferences']])->group('auth', 'sec', 'tenant');

it('reads a page in the same number of statements, however many there are', function () {
    $w = naWorld();
    $statements = 0;
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements++;
    });
    $count = function () use ($w, &$statements): int {
        $before = $statements;
        naCall($w['me'], 'GET', 'notifications?per_page=100')->assertOk();

        return $statements - $before;
    };
    $add = function () use ($w): void {
        $by = Fx::user();
        Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['task_id' => Fx::task($w['tenant'], $w['p']), 'actor_id' => $by]);
        Fx::notification($w['tenant'], $w['me']['tu'], $w['p'], ['type' => 'comment_mentioned', 'comment_id' => Fx::comment($w['tenant'], $w['p']), 'actor_id' => $by]);
    };
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    try {
        $add();
        $count(); // warms the permissions
        $one = $count();
        for ($i = 0; $i < 25; $i++) {
            $add();
        }
        $many = $count();
    } finally {
        Carbon::setTestNow();
    }

    expect($many)->toBe($one);
})->group('auth');
