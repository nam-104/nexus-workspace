<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Notification\Infrastructure\Jobs\PublishActivity;
use App\Modules\Project\Events\ProjectActivityRecorded;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http as Outgoing;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;
use Tests\Support\Http;
use Tests\Support\ReverbServer;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;
use Tests\Support\WebSocketClient;

// Task P3-09, steps 9.4 and 9.5: what is done in a project is heard on the realtime channels, by who may know of it and
// nobody else, also through real queue workers and under attack.

const RA_MAY = [
    'project.view', 'project.update', 'project.delete', 'project.manage_members', 'task.view', 'task.create', 'task.update', 'task.delete',
    'comment.create', 'comment.moderate', 'attachment.create', 'attachment.moderate',
];

beforeAll(fn () => ReverbServer::start());
afterAll(fn () => ReverbServer::stop());
beforeEach(function () {
    ReverbServer::connect();
    Storage::fake();
});

/**
 * Somebody of the tenant, in project P unless told otherwise.
 *
 * @return array{id: string, tu: string, headers: array<string, string>}
 */
function raPerson(string $tenant, ?string $project, string $scope): array
{
    $user = ScopeFixtures::person($tenant, null, ['project.view' => 'PARTICIPANT', 'task.view' => $scope]);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    if ($project !== null) {
        Fx::projectMember($tenant, $project, $tu, 'MEMBER');
    }

    return ['id' => (string) $user->id, 'tu' => $tu, 'headers' => raHeaders($tenant, $user)];
}

/** @return array<string, string> */
function raHeaders(string $tenant, User $user): array
{
    return ['Authorization' => 'Bearer '.ScopeFixtures::token($user), 'X-Tenant-ID' => $tenant];
}

/**
 * Project P with task T, made by "maker" and given to "holder", who see only their own tasks; so does "other", who follows
 * none. "all" sees every task of P. "boss" does everything, and is in nothing.
 *
 * @return array{tenant: string, ws: string, p: string, t: string, boss: array<string, string>, who: array<string, array{id: string, tu: string, headers: array<string, string>}>}
 */
function raWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    $p = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    $who = [];
    foreach (['all' => 'PARTICIPANT', 'maker' => 'OWN', 'holder' => 'OWN', 'other' => 'OWN'] as $name => $scope) {
        $who[$name] = raPerson($tenant, $p, $scope);
    }
    $t = Fx::task($tenant, $p, ['created_by' => $who['maker']['id'], 'assignee_tenant_user_id' => $who['holder']['tu']]);
    Fx::db()->table('projects')->where('id', $p)->update(['next_task_number' => 2]); // the fixture leaves it
    $boss = raHeaders($tenant, ScopeFixtures::person($tenant, null, array_fill_keys(RA_MAY, 'TENANT')));

    return compact('tenant', 'ws', 'p', 't', 'boss', 'who');
}

/**
 * @param  array<string, string>  $headers
 * @return array{client: WebSocketClient, channels: array<string, string>} type => name
 */
function raListen(array $headers, ?string $project): array
{
    $client = new WebSocketClient;
    $channels = [];
    foreach (Http::send('POST', '/api/v1/realtime/subscriptions', $headers, ['socket_id' => $client->socketId, 'project_id' => $project])->assertOk()->json('data') as $channel) {
        $client->subscribe($channel['name'], ['auth' => $channel['auth'], 'channel_data' => $channel['channel_data']]);
        expect($client->next()['event'])->toBe('pusher_internal:subscription_succeeded');
        $channels[$channel['type']] = $channel['name'];
    }

    return compact('client', 'channels');
}

/**
 * @param  array<mixed>  $w  what raWorld() gives
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function raDo(array $w, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, '/api/v1/'.$uri, $w['boss'], $body)->assertSuccessful();
}

/**
 * What each listener got since the last time, with the type of the channel for its name.
 *
 * @param  array<string, array{client: WebSocketClient, channels: array<string, string>}>  $listeners
 * @return array<string, list<array{string, string, mixed}>> name => [type of channel, event, data]
 */
function raHeard(array $listeners): array
{
    return array_map(fn (array $l): array => array_map(
        fn (array $e): array => [(string) array_search($e['channel'], $l['channels'], true), $e['event'], $e['data']], $l['client']->rest(),
    ), $listeners);
}

it('tells about a task who sees every task and who follows it, in ids only', function () {
    $w = raWorld();
    ['p' => $p, 't' => $t, 'who' => $who] = $w;
    $on = array_map(fn (array $person) => raListen($person['headers'], $p), $who);
    expect(array_keys($on['all']['channels']))->toContain('project.tasks')->and(array_keys($on['holder']['channels']))->not->toContain('project.tasks');

    // Exactly this, for whom; everybody else hears nothing.
    $heard = function (string $event, array $followers, string $task, array $more = [], ?string $notified = null) use ($on, $p): void {
        $data = ['project_id' => $p, 'task_id' => $task, ...$more];
        $want = array_map(fn (): array => [], $on);
        $want['all'] = [['project.tasks', $event, $data]];
        foreach ($followers as $name) {
            $want[$name] = [...($name === $notified ? [['user', 'notification.created', []]] : []), ['user', $event, $data]];
        }
        expect(raHeard($on))->toBe($want, $event);
    };

    $new = (string) raDo($w, 'POST', 'tasks', ['project_id' => $p, 'title' => 'Bí mật', 'assignee_id' => $who['holder']['id']])->json('data.id');
    $heard('task.created', ['holder'], $new, notified: 'holder');
    raDo($w, 'PATCH', "tasks/{$t}", ['title' => 'Bí mật', 'description' => 'Bí mật']);
    $heard('task.updated', ['maker', 'holder'], $t);
    raDo($w, 'PATCH', "tasks/{$t}", ['title' => 'Bí mật']);
    expect(raHeard($on))->toBe(array_map(fn (): array => [], $on)); // nothing changed
    raDo($w, 'POST', "tasks/{$t}/status", ['status' => 'DONE']);
    $heard('task.status_changed', ['maker', 'holder'], $t);
    raDo($w, 'POST', "tasks/{$t}/move", ['column_id' => Fx::columnOf($p, 'IN_PROGRESS'), 'after_task_id' => null, 'board_version' => Fx::db()->table('tasks')->where('id', $t)->value('board_version')]);
    $heard('task.moved', ['maker', 'holder'], $t);

    $comment = (string) raDo($w, 'POST', "tasks/{$t}/comments", ['body' => 'Bí mật'])->json('data.id');
    $heard('comment.created', ['maker', 'holder'], $t, ['id' => $comment]);
    raDo($w, 'PATCH', "comments/{$comment}", ['body' => 'Bí mật khác']);
    $heard('comment.updated', ['maker', 'holder'], $t, ['id' => $comment]);
    $file = (string) Http::upload("/api/v1/tasks/{$t}/attachments", $w['boss'], [], 'hello', 'bi-mat.txt')->assertCreated()->json('data.id');
    $heard('attachment.created', ['maker', 'holder'], $t, ['id' => $file]);
    raDo($w, 'DELETE', "attachments/{$file}");
    $heard('attachment.deleted', ['maker', 'holder'], $t, ['id' => $file]);
    raDo($w, 'DELETE', "comments/{$comment}");
    $heard('comment.deleted', ['maker', 'holder'], $t, ['id' => $comment]);

    // Who had it hears that it went, and nothing after that.
    raDo($w, 'PATCH', "tasks/{$t}", ['assignee_id' => $who['other']['id']]);
    $heard('task.updated', ['maker', 'holder', 'other'], $t, notified: 'other');
    raDo($w, 'PATCH', "tasks/{$t}", ['assignee_id' => null]);
    $heard('task.updated', ['maker', 'other'], $t);
    raDo($w, 'DELETE', "tasks/{$t}");
    $heard('task.deleted', ['maker'], $t);
})->group('auth', 'scope', 'sec', 'realtime');

it('tells about the project everybody who sees it, in ids only', function () {
    $w = raWorld();
    ['p' => $p, 'who' => $who] = $w;
    $on = array_map(fn (array $person) => raListen($person['headers'], $p), $who);
    $heard = function (string $event, string $id) use ($on, $p): void {
        expect(raHeard($on))->toBe(array_map(fn (): array => [['project', $event, ['project_id' => $p, 'id' => $id]]], $on), $event);
    };

    raDo($w, 'PATCH', "projects/{$p}", ['name' => 'Bí mật', 'description' => 'Bí mật']);
    $heard('project.updated', $p);
    raDo($w, 'PATCH', "projects/{$p}/members/{$who['other']['id']}", ['role' => 'MANAGER']);
    $heard('project.member_role_changed', $p);
    $heard('project_column.created', (string) raDo($w, 'POST', "projects/{$p}/columns", ['name' => 'Bí mật', 'status' => 'TODO'])->json('data.id'));
    $heard('project_label.created', (string) raDo($w, 'POST', "projects/{$p}/labels", ['name' => 'Bí mật', 'color' => '#00ff00'])->json('data.id'));
    $sprint = (string) raDo($w, 'POST', "projects/{$p}/sprints", ['name' => 'Bí mật', 'start_date' => '2027-02-01', 'end_date' => '2027-02-14'])->json('data.id');
    $heard('sprint.created', $sprint);
    raDo($w, 'POST', "projects/{$p}/sprints/{$sprint}/start");
    $heard('sprint.started', $sprint);
    $heard('comment.created', (string) raDo($w, 'POST', "projects/{$p}/comments", ['body' => 'Bí mật'])->json('data.id'));
    $heard('attachment.created', (string) Http::upload("/api/v1/projects/{$p}/attachments", $w['boss'], [], 'hello', 'bi-mat.txt')->assertCreated()->json('data.id'));
})->group('auth', 'scope', 'realtime');

it('tells who is mentioned that there is a notification, and nobody else, without saying of what', function () {
    $w = raWorld();
    ['p' => $p, 't' => $t, 'who' => $who] = $w;
    $on = array_map(fn (array $person) => raListen($person['headers'], null), $who);
    $notified = fn (): array => array_keys(array_filter(raHeard($on), fn (array $heard): bool => in_array(['user', 'notification.created', []], $heard, true)));

    // "other" does not see the task.
    raDo($w, 'POST', "tasks/{$t}/comments", ['body' => "Bí mật @{{$who['all']['id']}} @{{$who['holder']['id']}} @{{$who['other']['id']}}"]);
    expect($notified())->toBe(['all', 'holder']);

    Fx::notificationPreference($w['tenant'], $who['holder']['tu'], 'comment_mentioned', false, true);
    raDo($w, 'POST', "projects/{$p}/comments", ['body' => "Bí mật @{{$who['holder']['id']}} @{{$who['other']['id']}}"]);
    expect($notified())->toBe(['other']);
})->group('auth', 'scope', 'sec', 'realtime');

it('says that several tasks changed without saying which, and names a single one', function () {
    $w = raWorld();
    ['p' => $p, 't' => $t, 'tenant' => $tenant, 'who' => $who] = $w;
    $second = Fx::task($tenant, $p, ['created_by' => $who['other']['id']]);
    $labels = ['both' => Fx::projectLabel($tenant, $p, 'both'), 'one' => Fx::projectLabel($tenant, $p, 'one'), 'none' => Fx::projectLabel($tenant, $p, 'none')];
    Fx::taskLabel($tenant, $p, $t, $labels['both']);
    Fx::taskLabel($tenant, $p, $second, $labels['both']);
    Fx::taskLabel($tenant, $p, $t, $labels['one']);
    $on = array_map(fn (array $person) => raListen($person['headers'], $p), $who);

    foreach (['both' => [null, ['maker', 'holder', 'other']], 'one' => [$t, ['maker', 'holder']], 'none' => [false, []]] as $label => [$task, $followers]) {
        raDo($w, 'DELETE', "projects/{$p}/labels/{$labels[$label]}");
        $want = array_map(fn (): array => [['project', 'project_label.deleted', ['project_id' => $p, 'id' => $labels[$label]]]], $on);
        foreach ($task === false ? [] : ['all', ...$followers] as $name) {
            $want[$name][] = [$name === 'all' ? 'project.tasks' : 'user', 'task.updated', ['project_id' => $p, 'task_id' => $task]];
        }
        expect(raHeard($on))->toBe($want, $label);
    }
})->group('auth', 'scope', 'sec', 'realtime');

it('tells nobody who follows a task but sees it no more', function (Closure $lose, bool $hears) {
    $w = raWorld();
    $lose($w);
    $maker = raListen($w['who']['maker']['headers'], null);
    raDo($w, 'POST', "tasks/{$w['t']}/comments", ['body' => 'Bí mật']);

    expect(raHeard(['maker' => $maker])['maker'])->toHaveCount($hears ? 1 : 0);
})->with([
    'still there' => [fn () => null, true],
    'out of the project' => [fn (array $w) => raDo($w, 'DELETE', "projects/{$w['p']}/members/{$w['who']['maker']['id']}"), false],
    'without task.view' => [fn (array $w) => Fx::db()->table('role_permissions')->where('tenant_id', $w['tenant'])->where('data_scope', 'OWN')->delete(), false],
    'out of the project, but sees the whole tenant' => [function (array $w) {
        raDo($w, 'DELETE', "projects/{$w['p']}/members/{$w['who']['maker']['id']}");
        Fx::db()->table('role_permissions')->where('tenant_id', $w['tenant'])->where('data_scope', 'OWN')->update(['data_scope' => 'TENANT']);
    }, true],
    'owner of the workspace' => [function (array $w) {
        raDo($w, 'DELETE', "projects/{$w['p']}/members/{$w['who']['maker']['id']}");
        Fx::workspaceMember($w['tenant'], $w['ws'], $w['who']['maker']['tu'], 'OWNER');
    }, true],
])->group('auth', 'scope', 'sec', 'realtime');

it('is not heard in another tenant, nor on another project', function () {
    $w = raWorld();
    $there = raWorld();
    $q = Fx::project($w['tenant'], $w['ws'], 'Q', 'ACTIVE');
    $on = [
        'tenant' => raListen($there['who']['all']['headers'], $there['p']),
        'project' => raListen(raPerson($w['tenant'], $q, 'PARTICIPANT')['headers'], $q),
        'here' => raListen($w['who']['all']['headers'], $w['p']),
    ];
    raDo($w, 'PATCH', "tasks/{$w['t']}", ['title' => 'x']);
    raDo($w, 'PATCH', "projects/{$w['p']}", ['name' => 'x']);

    $heard = raHeard($on);
    expect($heard['tenant'])->toBe([])->and($heard['project'])->toBe([])->and($heard['here'])->toHaveCount(2);
})->group('auth', 'tenant', 'sec', 'realtime');

it('says nothing before the commit, nor of what is rolled back', function () {
    $w = raWorld();
    $on = ['all' => raListen($w['who']['all']['headers'], $w['p'])];
    $done = fn (string $action) => event(new ProjectActivityRecorded($action, $w['p'], 'project', $w['p'], null));
    $during = null;

    TenantRun::as($w['tenant'], function () use ($done, $on, &$during): void {
        try {
            DB::transaction(function () use ($done): void {
                $done('project.undone');
                throw new RuntimeException('no');
            });
        } catch (RuntimeException) {
        }
        $done('project.done');
        $during = raHeard($on)['all'];
    });
    expect(fn () => TenantRun::as($w['tenant'], function () use ($done): void {
        $done('project.undone');
        throw new RuntimeException('no');
    }))->toThrow(RuntimeException::class);

    expect($during)->toBe([])->and(array_column(raHeard($on)['all'], 1))->toBe(['project.done']);
})->group('auth', 'realtime');

it('keeps what was done when the realtime server is down, and reports that', function () {
    $w = raWorld();
    Fx::channelKey($w['tenant']);
    config(['broadcasting.connections.reverb.options.port' => 1]);
    Broadcast::purge('reverb');
    Exceptions::fake();
    raDo($w, 'PATCH', "tasks/{$w['t']}", ['title' => 'Mới']);

    expect(Fx::db()->table('tasks')->where('id', $w['t'])->value('title'))->toBe('Mới');
    Exceptions::assertReportedCount(1);
})->group('auth', 'realtime');

it('goes to the channels as they are when it is published, not when it was done', function () {
    $w = raWorld();
    $old = ['all' => raListen($w['who']['all']['headers'], $w['p'])];
    Fx::db()->table('realtime_channel_keys')->where('tenant_id', $w['tenant'])->update(['channel_key' => (string) Str::uuid()]);
    $new = ['all' => raListen($w['who']['all']['headers'], $w['p'])];
    TenantRun::as($w['tenant'], fn () => dispatch_sync(new PublishActivity('task.updated', $w['p'], taskIds: [$w['t']])));

    expect(raHeard($old)['all'])->toBe([])->and(raHeard($new)['all'])->toHaveCount(1);
})->group('auth', 'sec', 'realtime');

// Judged first and the key read after, somebody who loses their place in between would hear it on the new channels.
it('reads the channel key before it asks who may be told', function () {
    $w = raWorld();
    $old = ['maker' => raListen($w['who']['maker']['headers'], null)];
    $moved = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$moved, $w): void {
        if (! $moved && str_starts_with($sql, 'select distinct "tasks"."created_by"')) {
            $moved = true;
            Fx::db()->table('realtime_channel_keys')->where('tenant_id', $w['tenant'])->update(['channel_key' => (string) Str::uuid()]);
        }
    });
    TenantRun::as($w['tenant'], fn () => dispatch_sync(new PublishActivity('task.updated', $w['p'], taskIds: [$w['t']])));

    expect($moved)->toBeTrue()->and(raHeard($old)['maker'])->toHaveCount(1);
})->group('auth', 'sec', 'realtime');

it('asks and says nothing in a tenant where nobody ever listened', function () {
    $w = raWorld();
    $asked = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$asked): void {
        $asked += (int) str_starts_with($sql, 'select distinct "tasks"."created_by"');
    });
    raDo($w, 'PATCH', "tasks/{$w['t']}", ['title' => 'Mới']);

    expect($asked)->toBe(0)->and(Fx::db()->table('realtime_channel_keys')->where('tenant_id', $w['tenant'])->count())->toBe(0);
})->group('auth', 'realtime');

// --- Real queue:work processes, as in production (step 9.5) -----------------------------------------------------------

/** From here on jobs wait in a Redis queue of this test alone. */
function raQueue(): string
{
    $queue = 'realtime-test-'.bin2hex(random_bytes(6));
    config(['queue.default' => 'redis', 'queue.connections.redis.queue' => $queue]);

    return $queue;
}

/** @param  list<string>  $options */
function raWorker(string $queue, array $options = ['--stop-when-empty'], ?int $port = null): Process
{
    $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'redis', '--queue='.$queue, '--sleep=0', ...$options], base_path(), [
        'APP_ENV' => 'testing', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'DB_URL' => '',
        'QUEUE_CONNECTION' => 'redis', 'CACHE_STORE' => 'array', 'REDIS_CLIENT' => 'predis', 'LOG_CHANNEL' => 'null',
        'BROADCAST_CONNECTION' => 'reverb', 'REVERB_HOST' => '127.0.0.1', 'REVERB_PORT' => (string) ($port ?? ReverbServer::$port), 'REVERB_SCHEME' => 'http',
        'REVERB_APP_ID' => 'test', 'REVERB_APP_KEY' => ReverbServer::KEY, 'REVERB_APP_SECRET' => ReverbServer::SECRET,
    ]);

    return $worker->setTimeout(60);
}

function raForget(string $queue): void
{
    foreach (['', ':notify', ':reserved', ':delayed'] as $part) {
        Redis::connection()->del("queues:{$queue}{$part}");
    }
}

it('keeps the tenants apart when several workers publish for all of them at once', function () {
    $queue = raQueue();
    $worlds = $on = [];
    foreach (['a', 'b', 'c'] as $name) {
        $worlds[$name] = raWorld();
        foreach (['all', 'maker'] as $who) {
            $on["{$name} {$who}"] = raListen($worlds[$name]['who'][$who]['headers'], $worlds[$name]['p']);
        }
    }
    $rounds = 10;
    for ($i = 0; $i < $rounds; $i++) {
        foreach ($worlds as $w) {
            raDo($w, 'PATCH', "tasks/{$w['t']}", ['title' => "Bí mật {$i}"]);
        }
    }
    // The channels of c move while all of that still waits.
    raDo($worlds['c'], 'DELETE', "projects/{$worlds['c']['p']}/members/{$worlds['c']['who']['other']['id']}");
    expect(array_filter(raHeard($on)))->toBe([]); // nobody has worked yet

    $workers = [raWorker($queue), raWorker($queue), raWorker($queue)];
    try {
        foreach ($workers as $worker) {
            $worker->start();
        }
        foreach ($workers as $worker) {
            expect($worker->wait())->toBe(0, $worker->getOutput().$worker->getErrorOutput());
        }
        $left = (int) Redis::connection()->llen("queues:{$queue}") + (int) Redis::connection()->zcard("queues:{$queue}:delayed");
    } finally {
        raForget($queue);
    }

    // More than one of them had work to do, or this says nothing about several at once.
    expect(count(array_filter($workers, fn (Process $worker): bool => str_contains($worker->getOutput(), 'PublishActivity'))))->toBeGreaterThan(1)
        ->and($left)->toBe(0);
    $heard = raHeard($on);
    foreach (['a', 'b'] as $name) {
        $data = ['project_id' => $worlds[$name]['p'], 'task_id' => $worlds[$name]['t']];
        expect($heard["{$name} all"])->toBe(array_fill(0, $rounds, ['project.tasks', 'task.updated', $data]))
            ->and($heard["{$name} maker"])->toBe(array_fill(0, $rounds, ['user', 'task.updated', $data]));
    }
    expect($heard['c all'])->toBe([['tenant', 'channel.rotated', []]])->and($heard['c maker'])->toBe([['tenant', 'channel.rotated', []]]);
})->group('auth', 'tenant', 'sec', 'realtime', 'redis');

it('judges who may be told when the worker gets to it, not when it was done', function () {
    $w = raWorld();
    $queue = raQueue();
    Fx::channelKey($w['tenant']);
    raDo($w, 'PATCH', "tasks/{$w['t']}", ['title' => 'Bí mật']);
    raDo($w, 'DELETE', "projects/{$w['p']}/members/{$w['who']['maker']['id']}");
    // On the new channels, as somebody who asked again.
    $on = ['maker' => raListen($w['who']['maker']['headers'], null), 'holder' => raListen($w['who']['holder']['headers'], null)];
    try {
        $worker = raWorker($queue);
        expect($worker->run())->toBe(0, $worker->getOutput().$worker->getErrorOutput());
    } finally {
        raForget($queue);
    }

    $heard = raHeard($on);
    expect($heard['maker'])->toBe([])->and($heard['holder'])->toBe([['user', 'task.updated', ['project_id' => $w['p'], 'task_id' => $w['t']]]]);
})->group('auth', 'scope', 'sec', 'realtime', 'redis');

it('tries again when the realtime server did not answer', function () {
    $w = raWorld();
    $on = ['all' => raListen($w['who']['all']['headers'], $w['p'])];
    $queue = raQueue();
    raDo($w, 'PATCH', "tasks/{$w['t']}", ['title' => 'Mới']);
    try {
        raWorker($queue, ['--once'], port: 1)->run();
        $waiting = (int) Redis::connection()->zcard("queues:{$queue}:delayed");
        $before = raHeard($on)['all'];
        sleep(3); // the first backoff is 2 seconds
        raWorker($queue)->run();
    } finally {
        raForget($queue);
    }

    expect($waiting)->toBe(1)->and($before)->toBe([])->and(raHeard($on)['all'])->toHaveCount(1);
})->group('auth', 'realtime', 'redis');

// --- Attacks by somebody of the tenant who sees only their own tasks (step 9.5) ---------------------------------------

/**
 * "other" of raWorld() on a connection of their own, with what they were rightly given.
 *
 * @param  array<mixed>  $w
 * @return array{client: WebSocketClient, given: array<string, array{type: string, name: string, auth: string, channel_data: string}>}
 */
function raAttacker(array $w): array
{
    $client = new WebSocketClient;
    $given = Http::send('POST', '/api/v1/realtime/subscriptions', $w['who']['other']['headers'], ['socket_id' => $client->socketId, 'project_id' => $w['p']])->assertOk()->json('data');

    return ['client' => $client, 'given' => array_column((array) $given, null, 'type')];
}

it('does not let a signature open anything but what it was made for', function () {
    $w = raWorld();
    $there = raWorld();
    Fx::channelKey($there['tenant']);
    ['client' => $client, 'given' => $given] = raAttacker($w);
    $key = fn (array $world): string => (string) Fx::db()->table('realtime_channel_keys')->where('tenant_id', $world['tenant'])->value('channel_key');
    $holder = $w['who']['holder']['id'];
    $tries = [
        'the tasks, by the project' => [$given['project']['name'].'.tasks', $given['project']],
        'another person, by their own' => [str_replace($w['who']['other']['id'], $holder, $given['user']['name']), $given['user']],
        'another tenant whose key leaked' => ["private-tenant.{$there['tenant']}.{$key($there)}.tenant", $given['tenant']],
        'as another person' => [$given['user']['name'], ['channel_data' => (string) json_encode(['user_id' => $holder])] + $given['user']],
        'without the person' => [$given['user']['name'], ['channel_data' => ''] + $given['user']],
        'presence' => ['presence-'.substr($given['project']['name'], 8), $given['project']],
        'encrypted' => ['private-encrypted-'.substr($given['project']['name'], 8), $given['project']],
    ];
    foreach ($tries as $what => [$channel, $signature]) {
        $client->subscribe($channel, ['auth' => $signature['auth'], 'channel_data' => $signature['channel_data']]);
        expect($client->next())->toMatchArray(['event' => 'pusher:error', 'data' => ['code' => 4009, 'message' => 'Connection is unauthorized']], $what);
    }
    // Nor on another connection, which is what somebody who got hold of it would have.
    $second = new WebSocketClient;
    $second->subscribe($given['project']['name'], ['auth' => $given['project']['auth'], 'channel_data' => $given['project']['channel_data']]);
    expect($second->next()['event'])->toBe('pusher:error');

    raDo($w, 'PATCH', "tasks/{$w['t']}", ['title' => 'Bí mật']);
    raDo($there, 'PATCH', "projects/{$there['p']}", ['name' => 'Bí mật']);
    expect($client->rest())->toBe([])->and($second->rest())->toBe([]);
})->group('auth', 'tenant', 'scope', 'sec', 'realtime');

it('publishes nothing on the channels that need no signature, whatever they are called', function () {
    $w = raWorld();
    raListen($w['who']['all']['headers'], $w['p']);
    ['client' => $client, 'given' => $given] = raAttacker($w);
    $bare = substr($given['project']['name'], 8);
    foreach ([$bare, "{$bare}.tasks", "cache-{$bare}.tasks", "Private-{$bare}.tasks", " private-{$bare}.tasks", '*', 'private*'] as $channel) {
        $client->subscribe($channel, ['auth' => '']);
    }
    $client->rest();
    raDo($w, 'PATCH', "tasks/{$w['t']}", ['title' => 'Bí mật']);
    raDo($w, 'PATCH', "projects/{$w['p']}", ['name' => 'Bí mật']);

    expect($client->rest())->toBe([]);
})->group('auth', 'sec', 'realtime');

it('hears nothing any more with signatures kept from before the access was lost', function () {
    $w = raWorld();
    ['client' => $client, 'given' => $given] = raAttacker($w);
    $join = function () use ($client, $given): void {
        foreach (['user', 'project'] as $type) {
            $client->subscribe($given[$type]['name'], ['auth' => $given[$type]['auth'], 'channel_data' => $given[$type]['channel_data']]);
            expect($client->next()['event'])->toBe('pusher_internal:subscription_succeeded');
        }
    };
    $join();
    raDo($w, 'DELETE', "projects/{$w['p']}/members/{$w['who']['other']['id']}");
    $client->rest();
    foreach (['user', 'project'] as $type) {
        $client->send(['event' => 'pusher:unsubscribe', 'data' => ['channel' => $given[$type]['name']]]);
    }
    $join(); // the server still takes them: only the names tell the old channels from the new
    raDo($w, 'PATCH', "projects/{$w['p']}", ['name' => 'Bí mật']);
    raDo($w, 'POST', "projects/{$w['p']}/comments", ['body' => 'Bí mật']);

    expect($client->rest())->toBe([]);
})->group('auth', 'scope', 'sec', 'realtime');

it('answers nothing about its channels, and takes no order, without the secret', function (string $method, string $path) {
    $w = raWorld();
    $on = ['all' => raListen($w['who']['all']['headers'], $w['p'])];
    $name = $on['all']['channels']['project'];
    $path = strtr($path, ['{channel}' => $name, '{user}' => $w['who']['all']['id']]);
    $body = $method === 'POST' ? ['name' => 'task.updated', 'channels' => [$name], 'data' => '{}'] : [];
    $url = 'http://127.0.0.1:'.ReverbServer::$port."/apps/test/{$path}?auth_key=".ReverbServer::KEY.'&auth_version=1.0&auth_timestamp='.time().'&auth_signature='.str_repeat('0', 64);
    $answer = Outgoing::withBody((string) json_encode($body), 'application/json')->send($method, $url);

    expect($answer->status())->toBe(401)->and($answer->body())->not->toContain($w['tenant'])
        ->and(raHeard($on)['all'])->toBe([])->and($on['all']['client']->isClosed(0.1))->toBeFalse();
})->with([
    'the channels' => ['GET', 'channels'], 'a channel' => ['GET', 'channels/{channel}'], 'the connections' => ['GET', 'connections'],
    'an event' => ['POST', 'events'], 'several' => ['POST', 'batch_events'], 'the end of somebody' => ['POST', 'users/{user}/terminate_connections'],
])->group('auth', 'sec', 'realtime');

it('ends the connection of who floods the server, and serves the others', function () {
    $w = raWorld();
    $on = ['all' => raListen($w['who']['all']['headers'], $w['p'])];
    $flood = new WebSocketClient;
    for ($i = 0; $i < 130; $i++) {
        try {
            $flood->send(['event' => 'pusher:ping']);
        } catch (Throwable) {
            break; // closed already
        }
    }
    $closed = $flood->isClosed();
    raDo($w, 'PATCH', "projects/{$w['p']}", ['name' => 'Mới']);

    expect($closed)->toBeTrue()->and(raHeard($on)['all'])->toHaveCount(1);
})->group('auth', 'sec', 'realtime');
