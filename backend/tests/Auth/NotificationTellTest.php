<?php

use App\Modules\Notification\Infrastructure\Jobs\AnnounceNotifications;
use App\Modules\Notification\Infrastructure\Jobs\TakeNotificationsForEmail;
use App\Modules\Project\Events\ProjectActivityRecorded;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P3-10, step 10.2: who is notified when a task is given to somebody and when a comment mentions people. What goes over
// the realtime channels is in RealtimeActivityTest.

beforeEach(fn () => Queue::fake([AnnounceNotifications::class, TakeNotificationsForEmail::class]));

/**
 * @param  array<string, string>  $grants
 * @return array{id: string, tu: string, token: string}
 */
function ntPerson(string $tenant, ?string $project, array $grants = ['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT', 'task.create' => 'PARTICIPANT', 'task.update' => 'PARTICIPANT', 'comment.create' => 'TENANT']): array
{
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    if ($project !== null) {
        Fx::projectMember($tenant, $project, $tu, 'MEMBER');
    }

    return ['id' => (string) $user->id, 'tu' => $tu, 'token' => ScopeFixtures::token($user)];
}

/**
 * Project P with task T, which ann made; ann, bob and cat are in it.
 *
 * @return array{tenant: string, ws: string, p: string, t: string, ann: array{id: string, tu: string, token: string}, bob: array{id: string, tu: string, token: string}, cat: array{id: string, tu: string, token: string}}
 */
function ntWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    $p = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    [$ann, $bob, $cat] = [ntPerson($tenant, $p), ntPerson($tenant, $p), ntPerson($tenant, $p)];
    $t = Fx::task($tenant, $p, ['created_by' => $ann['id']]);
    Fx::db()->table('projects')->where('id', $p)->update(['next_task_number' => 2]); // the fixture leaves it

    return compact('tenant', 'ws', 'p', 't', 'ann', 'bob', 'cat');
}

/**
 * @param  array<mixed>  $w
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function ntDo(array $w, string $who, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, '/api/v1/'.$uri, ['Authorization' => 'Bearer '.$w[$who]['token'], 'X-Tenant-ID' => $w['tenant']], $body)->assertSuccessful();
}

/**
 * The notifications of the tenant since the last time, in the order they were made; it also empties the table.
 *
 * @param  array<mixed>  $w
 * @return list<array{string, string, string|null, string|null, string|null}> who, type, task, comment, actor
 */
function ntTold(array $w): array
{
    $names = [];
    foreach ($w as $name => $person) {
        if (is_array($person)) {
            $names[$person['tu']] = $name;
        }
    }
    $rows = Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->orderBy('created_at')->orderBy('id')->get();
    Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->delete();

    return array_values($rows->map(function (stdClass $row) use ($w, $names): array {
        expect($row->project_id)->toBe($w['p'])->and($row->read_at)->toBeNull()->and($row->email_taken_at)->toBeNull();

        return [$names[$row->tenant_user_id] ?? '?', $row->type, $row->task_id, $row->comment_id, $row->actor_id];
    })->all());
}

/** @param  array<mixed>  $w */
function ntAt(array $w, string ...$who): string
{
    return implode(' ', array_map(fn (string $name): string => "@{{$w[$name]['id']}}", $who));
}

it('tells who is given a task, every time it comes to them, and never who gives it to themselves or loses it', function () {
    $w = ntWorld();
    ['t' => $t, 'ann' => $ann, 'bob' => $bob, 'cat' => $cat] = $w;
    $give = fn (?string $to) => ntDo($w, 'ann', 'PATCH', "tasks/{$t}", ['assignee_id' => $to]);

    $new = (string) ntDo($w, 'ann', 'POST', 'tasks', ['project_id' => $w['p'], 'title' => 'x', 'assignee_id' => strtoupper($bob['id'])])->json('data.id');
    expect(ntTold($w))->toBe([['bob', 'task_assigned', $new, null, $ann['id']]]);

    $give($bob['id']);
    $give($cat['id']);
    $give($bob['id']);
    expect(array_column(ntTold($w), 0))->toBe(['bob', 'cat', 'bob']);

    $give($bob['id']); // has it already
    ntDo($w, 'ann', 'PATCH', "tasks/{$t}", ['title' => 'Another', 'assignee_id' => $bob['id']]);
    ntDo($w, 'ann', 'POST', "tasks/{$t}/status", ['status' => 'DONE']);
    $give(null);
    $give($ann['id']);
    ntDo($w, 'ann', 'POST', 'tasks', ['project_id' => $w['p'], 'title' => 'x', 'assignee_id' => strtoupper($ann['id'])]);
    ntDo($w, 'ann', 'POST', 'tasks', ['project_id' => $w['p'], 'title' => 'x']);
    expect(ntTold($w))->toBe([]);
})->group('auth');

it('tells who is mentioned, once per comment, and not who writes it', function (string $on) {
    $w = ntWorld();
    $task = $on === 'tasks' ? $w['t'] : null;
    $comment = (string) ntDo($w, 'ann', 'POST', "{$on}/".($task ?? $w['p']).'/comments', ['body' => 'Hi '.ntAt($w, 'ann', 'bob', 'bob')])->json('data.id');
    $row = fn (string $who): array => [$who, 'comment_mentioned', $task, $comment, $w['ann']['id']];
    $rows = fn (): int => Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->count();
    $change = fn (string $body) => ntDo($w, 'ann', 'PATCH', "comments/{$comment}", ['body' => $body]);
    expect($rows())->toBe(1);

    // Only who is new; taken out and put back in is not.
    $change('Hello '.ntAt($w, 'bob'));
    $change('Hello');
    $change('Hello '.ntAt($w, 'bob'));
    expect($rows())->toBe(1);
    // Nor does he keep the news from who comes in along with him.
    $change('Hello');
    $change('Hello '.ntAt($w, 'bob', 'cat'));
    expect(ntTold($w))->toBe([$row('bob'), $row('cat')]);

    ntDo($w, 'ann', 'POST', "{$on}/".($task ?? $w['p']).'/comments', ['body' => 'Nobody']);
    ntDo($w, 'ann', 'DELETE', "comments/{$comment}");
    expect(ntTold($w))->toBe([]);
})->with(['tasks', 'projects'])->group('auth');

it('does not tell who was mentioned before there were notifications, when the comment changes', function () {
    $w = ntWorld();
    $comment = Fx::comment($w['tenant'], $w['p'], ['task_id' => $w['t'], 'created_by' => $w['ann']['id'], 'body' => ntAt($w, 'bob')]);
    Fx::commentMention($w['tenant'], $comment, $w['bob']['tu']);
    ntDo($w, 'ann', 'PATCH', "comments/{$comment}", ['body' => ntAt($w, 'bob', 'cat')]);

    expect(array_column(ntTold($w), 0))->toBe(['cat']);
})->group('auth');

it('announces to those who have a new one in the app, and only to them', function () {
    $w = ntWorld();
    Fx::notificationPreference($w['tenant'], $w['cat']['tu'], 'comment_mentioned', false, true);
    $comment = (string) ntDo($w, 'ann', 'POST', "tasks/{$w['t']}/comments", ['body' => ntAt($w, 'bob', 'cat')])->json('data.id');
    Queue::assertPushedTimes(AnnounceNotifications::class, 1);
    Queue::assertPushed(AnnounceNotifications::class, fn (AnnounceNotifications $job): bool => $job->userIds === [$w['bob']['id']]);

    // Mentioned again in the same comment: nothing new, nothing to announce.
    ntDo($w, 'ann', 'PATCH', "comments/{$comment}", ['body' => 'x']);
    ntDo($w, 'ann', 'PATCH', "comments/{$comment}", ['body' => ntAt($w, 'bob')]);
    Queue::assertPushedTimes(AnnounceNotifications::class, 1);
})->group('auth');

it('follows what a person chose for that type', function (bool $inApp, bool $byEmail) {
    $w = ntWorld();
    Fx::notificationPreference($w['tenant'], $w['bob']['tu'], 'task_assigned', $inApp, $byEmail);
    Fx::notificationPreference($w['tenant'], $w['cat']['tu'], 'task_assigned', false, false); // of somebody else
    ntDo($w, 'ann', 'PATCH', "tasks/{$w['t']}", ['assignee_id' => $w['bob']['id']]);
    ntDo($w, 'ann', 'POST', "tasks/{$w['t']}/comments", ['body' => ntAt($w, 'bob')]);

    $rows = Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->orderBy('created_at')->get()->map(fn (stdClass $row) => [$row->type, $row->in_app, $row->by_email])->all();
    // The other type has no choice: on in both.
    expect($rows)->toBe([...($inApp || $byEmail ? [['task_assigned', $inApp, $byEmail]] : []), ['comment_mentioned', true, true]]);
})->with(['app only' => [true, false], 'email only' => [false, true], 'both' => [true, true], 'neither' => [false, false]])->group('auth');

it('tells of a mention exactly who can open the place', function (string $on, array $grants, string $place, bool $told) {
    $w = ntWorld();
    $w['dan'] = ntPerson($w['tenant'], $place === 'owner' ? null : $w['p'], $grants);
    if ($place === 'owner') {
        Fx::workspaceMember($w['tenant'], $w['ws'], $w['dan']['tu'], 'OWNER');
    } elseif ($place !== 'member') {
        Fx::db()->table('tasks')->where('id', $w['t'])->update($place === 'maker' ? ['created_by' => $w['dan']['id']] : ['assignee_tenant_user_id' => $w['dan']['tu']]);
    }
    $id = $on === 'tasks' ? $w['t'] : $w['p'];
    ntDo($w, 'ann', 'POST', "{$on}/{$id}/comments", ['body' => ntAt($w, 'dan')]);

    // What the API itself says of them, so that the two cannot part.
    $opens = Http::send('GET', "/api/v1/{$on}/{$id}", ['Authorization' => 'Bearer '.$w['dan']['token'], 'X-Tenant-ID' => $w['tenant']])->status() === 200;
    expect([ntTold($w) !== [], $opens])->toBe([$told, $told]);
})->with([
    'task: every one of the project' => ['tasks', ['task.view' => 'PARTICIPANT'], 'member', true],
    'task: every one of the tenant' => ['tasks', ['task.view' => 'TENANT'], 'member', true],
    'task: only their own, not this' => ['tasks', ['task.view' => 'OWN'], 'member', false],
    'task: only their own, made it' => ['tasks', ['task.view' => 'OWN'], 'maker', true],
    'task: only their own, has it' => ['tasks', ['task.view' => 'OWN'], 'holder', true],
    'task: none, has it' => ['tasks', ['project.view' => 'TENANT'], 'holder', false],
    'task: owner of the workspace' => ['tasks', ['task.view' => 'PARTICIPANT'], 'owner', true],
    'project: seen' => ['projects', ['project.view' => 'PARTICIPANT'], 'member', true],
    'project: owner of the workspace' => ['projects', ['project.view' => 'PARTICIPANT'], 'owner', true],
    'project: only its tasks' => ['projects', ['task.view' => 'TENANT'], 'member', false],
])->group('auth', 'scope', 'sec');

it('does not tell who is given a task they may not see', function () {
    $w = ntWorld();
    $w['dan'] = ntPerson($w['tenant'], $w['p'], ['project.view' => 'PARTICIPANT']);
    ntDo($w, 'ann', 'PATCH', "tasks/{$w['t']}", ['assignee_id' => $w['dan']['id']]);

    expect(ntTold($w))->toBe([]);
})->group('auth', 'scope', 'sec');

it('leaves nothing of an action that is rolled back, and announces nothing', function () {
    $w = ntWorld();
    expect(fn () => TenantRun::as($w['tenant'], function () use ($w): void {
        event(new ProjectActivityRecorded('task.updated', $w['p'], 'task', $w['t'], null, [], ['assignee_id' => $w['bob']['id']]));
        expect(DB::table('notifications')->count())->toBe(1);
        Queue::assertNothingPushed();
        throw new RuntimeException('no');
    }))->toThrow(RuntimeException::class, 'no');

    expect(ntTold($w))->toBe([]);
    Queue::assertNothingPushed();
})->group('auth');

it('lets the action go on when the notifications cannot be written, and reports it without the values', function () {
    $w = ntWorld();
    Exceptions::fake();
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'insert into "notifications"')) {
            DB::select('select 1 / 0'); // the database itself refuses, which ends the savepoint
        }
    });
    $made = ntDo($w, 'ann', 'POST', "tasks/{$w['t']}/comments", ['body' => 'Bí mật '.ntAt($w, 'bob')]);

    expect(Fx::db()->table('comments')->where('id', $made->json('data.id'))->count())->toBe(1)
        ->and(Fx::db()->table('activities')->where('tenant_id', $w['tenant'])->count())->toBe(1)
        ->and(ntTold($w))->toBe([]);
    Exceptions::assertReportedCount(1);
    // Exactly this: the message of the query itself would hold the ids.
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === "The notifications [comment_mentioned] of project [{$w['p']}] were not written: Illuminate\\Database\\QueryException [22012]");
    Queue::assertNothingPushed();
})->group('auth', 'sec');

it('keeps the action and the notification when the queue does not take the announcement', function () {
    $w = ntWorld();
    Exceptions::fake();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('queue down'));
    ntDo($w, 'ann', 'PATCH', "tasks/{$w['t']}", ['assignee_id' => $w['bob']['id']]);

    expect(array_column(ntTold($w), 0))->toBe(['bob']);
})->group('auth');

it('takes the same few statements for twenty people as for one', function () {
    $w = ntWorld();
    $crowd = array_map(fn (): string => ntPerson($w['tenant'], $w['p'])['id'], range(1, 20));
    $statements = 0;
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements += (int) preg_match('/"(notifications|notification_preferences|project_members|workspace_members|roles)"/', $query->sql);
    });
    $count = function (array $ids) use ($w, &$statements): int {
        // The permissions of each are read once and then cached: warm them.
        ntDo($w, 'ann', 'POST', "tasks/{$w['t']}/comments", ['body' => implode(' ', array_map(fn (string $id): string => "@{{$id}}", $ids))]);
        $before = $statements;
        ntDo($w, 'ann', 'POST', "tasks/{$w['t']}/comments", ['body' => implode(' ', array_map(fn (string $id): string => "@{{$id}}", $ids))]);

        return $statements - $before;
    };
    $one = $count(array_slice($crowd, 0, 1));

    expect($count($crowd))->toBe($one)->and(Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->count())->toBe(42);
})->group('auth');
