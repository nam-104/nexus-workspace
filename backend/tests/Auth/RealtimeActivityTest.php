<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Notification\Infrastructure\Jobs\PublishActivity;
use App\Modules\Project\Events\ProjectActivityRecorded;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\ReverbServer;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;
use Tests\Support\WebSocketClient;

// Task P3-09, step 9.4: what is done in a project is heard on the realtime channels, by who may know of it and nobody else.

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
    $heard = function (string $event, array $followers, string $task, array $more = []) use ($on, $p): void {
        $data = ['project_id' => $p, 'task_id' => $task, ...$more];
        $want = array_map(fn (): array => [], $on);
        $want['all'] = [['project.tasks', $event, $data]];
        foreach ($followers as $name) {
            $want[$name] = [['user', $event, $data]];
        }
        expect(raHeard($on))->toBe($want, $event);
    };

    $new = (string) raDo($w, 'POST', 'tasks', ['project_id' => $p, 'title' => 'Bí mật', 'assignee_id' => $who['holder']['id']])->json('data.id');
    $heard('task.created', ['holder'], $new);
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
    $heard('task.updated', ['maker', 'holder', 'other'], $t);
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
