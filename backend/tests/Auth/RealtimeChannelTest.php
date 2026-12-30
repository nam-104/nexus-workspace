<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Notification\Infrastructure\Persistence\Models\ChannelKey;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\ReverbServer;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\WebSocketClient;

// Task P3-09, step 9.2: who is signed in to which realtime channel (POST /realtime/subscriptions).

const RT_SEES = ['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT'];

beforeAll(fn () => ReverbServer::start());
afterAll(fn () => ReverbServer::stop());

/**
 * A tenant with project P, and a person who is a MEMBER of it (or not).
 *
 * @param  array<string, string>  $grants
 * @return array{tenant: string, ws: string, project: string, user: User, tu: string, headers: array<string, string>}
 */
function rtWorld(array $grants = RT_SEES, bool $member = true): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    $project = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    if ($member) {
        Fx::projectMember($tenant, $project, $tu, 'MEMBER');
    }

    return compact('tenant', 'ws', 'project', 'user', 'tu') + ['headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($user), 'X-Tenant-ID' => $tenant]];
}

/**
 * @param  array{headers: array<string, string>}  $world
 * @return TestResponse<Response>
 */
function rtOpen(array $world, mixed $project = null, mixed $socket = '12.34'): TestResponse
{
    return Http::send('POST', '/api/v1/realtime/subscriptions', $world['headers'], ['socket_id' => $socket, 'project_id' => $project]);
}

/**
 * @param  array{headers: array<string, string>}  $world
 * @return list<string>
 */
function rtTypes(array $world, ?string $project): array
{
    return array_column((array) rtOpen($world, $project)->assertOk()->json('data'), 'type');
}

function rtKey(string $tenant): ?string
{
    return Fx::db()->table('realtime_channel_keys')->where('tenant_id', $tenant)->value('channel_key');
}

/** Runs once, on another connection and committed at once, right before the request reads the channel key. */
function rtBeforeKeyIsRead(Closure $do): void
{
    $done = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$done, $do): void {
        if (! $done && str_starts_with($sql, 'select') && str_contains($sql, 'realtime_channel_keys')) {
            $done = true;
            $do();
        }
    });
}

it('names the channels by tenant, key and what they are of, and signs them for the connection and the person', function () {
    $world = rtWorld();
    $response = rtOpen($world, strtoupper($world['project']))->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $user = $world['user']->id;
    $base = "private-tenant.{$world['tenant']}.".rtKey($world['tenant']);
    $data = json_encode(['user_id' => $user]);
    $channel = fn (string $type, string $name) => [
        'type' => $type, 'name' => $name,
        'auth' => ReverbServer::KEY.':'.hash_hmac('sha256', "12.34:{$name}:{$data}", ReverbServer::SECRET),
        'channel_data' => $data,
    ];
    expect($response->json('data'))->toBe([
        $channel('tenant', "{$base}.tenant"),
        $channel('user', "{$base}.user.{$user}"),
        $channel('project', "{$base}.project.{$world['project']}"),
        $channel('project.tasks', "{$base}.project.{$world['project']}.tasks"),
    ]);
})->group('auth', 'tenant', 'realtime');

it('signs in to channels the realtime server accepts, and that carry what is published there', function () {
    ReverbServer::connect();
    $world = rtWorld();
    $client = new WebSocketClient;

    foreach (rtOpen($world, $world['project'], $client->socketId)->assertOk()->json('data') as $channel) {
        $client->subscribe($channel['name'], ['auth' => $channel['auth'], 'channel_data' => $channel['channel_data']]);
        expect($client->next())->toMatchArray(['event' => 'pusher_internal:subscription_succeeded', 'channel' => $channel['name']]);
        Broadcast::connection('reverb')->broadcast([$channel['name']], 'changed', ['id' => 'x']);
        expect($client->next())->toBe(['event' => 'changed', 'channel' => $channel['name'], 'data' => ['id' => 'x']]);
    }
})->group('auth', 'realtime');

it('opens only the channel of the person without a project', function () {
    $world = rtWorld([], member: false);

    expect(rtTypes($world, null))->toBe(['tenant', 'user'])
        ->and(array_column((array) Http::send('POST', '/api/v1/realtime/subscriptions', $world['headers'], ['socket_id' => '1.2'])->assertOk()->json('data'), 'type'))->toBe(['tenant', 'user']);
})->group('auth', 'realtime');

it('opens the channel of the tasks only for who sees every task of the project', function (array $grants, array $types) {
    $world = rtWorld($grants);
    // One of the tasks is theirs, which does not make them see the others.
    Fx::task($world['tenant'], $world['project'], ['created_by' => $world['user']->id, 'assignee_tenant_user_id' => $world['tu']]);

    expect(rtTypes($world, $world['project']))->toBe($types);
})->with([
    'every task of the tenant' => [['project.view' => 'TENANT', 'task.view' => 'TENANT'], ['tenant', 'user', 'project', 'project.tasks']],
    'the tasks of their projects' => [RT_SEES, ['tenant', 'user', 'project', 'project.tasks']],
    'their own tasks' => [['project.view' => 'PARTICIPANT', 'task.view' => 'OWN'], ['tenant', 'user', 'project']],
    'no tasks' => [['project.view' => 'PARTICIPANT'], ['tenant', 'user', 'project']],
])->group('auth', 'scope', 'rbac', 'realtime');

it('does not open the tasks of a project somebody sees without being in it, when their tasks are those of their projects', function () {
    $world = rtWorld(['project.view' => 'TENANT', 'task.view' => 'PARTICIPANT'], member: false);

    expect(rtTypes($world, $world['project']))->toBe(['tenant', 'user', 'project']);
})->group('auth', 'scope', 'realtime');

it('refuses a project the person does not see, and signs nothing then', function (Closure $which, int $status) {
    $world = rtWorld();
    $response = rtOpen($world, $which($world));

    expect($response->getStatusCode())->toBe($status)->and($response->getContent())->not->toContain('private-');
})->with([
    'they are not in' => [fn (array $w) => Fx::project($w['tenant'], $w['ws'], 'Q', 'ACTIVE'), 403],
    'deleted' => [function (array $w) {
        Fx::db()->table('projects')->where('id', $w['project'])->update(['deleted_at' => now()]);

        return $w['project'];
    }, 404],
    'of another tenant' => [function () {
        $other = Fx::tenant();

        return Fx::project($other, Fx::workspace($other), 'P', 'ACTIVE');
    }, 404],
    'that never was' => [fn () => (string) Str::uuid(), 404],
])->group('auth', 'scope', 'tenant', 'sec', 'realtime');

it('refuses the project without project.view, whatever tasks they see', function () {
    $world = rtWorld(['task.view' => 'TENANT']);

    rtOpen($world, $world['project'])->assertForbidden();
})->group('auth', 'rbac', 'realtime');

it('takes no socket id but two numbers with a dot, so nothing else can be signed', function (mixed $socket) {
    $world = rtWorld();

    rtOpen($world, null, $socket)->assertStatus(422)->assertJsonPath('error.details.fields.socket_id.0', fn ($message) => is_string($message));
})->with([
    'another channel in it' => '1.2:private-tenant.x', 'a colon' => '1.2:', 'no dot' => '12', 'three parts' => '1.2.3', 'letters' => 'a.b',
    'a line break inside' => "1.2\n3.4", 'digits of another script' => '١.٢', 'empty' => '', 'nothing' => null, 'a list' => [['1.2']], 'a number' => 1.2, 'too long' => str_repeat('1', 49).'.1',
])->group('auth', 'sec', 'realtime');

it('takes no project id but a uuid', function (mixed $project) {
    rtOpen(rtWorld(), $project)->assertStatus(422)->assertJsonPath('error.details.fields.project_id.0', fn ($message) => is_string($message));
})->with(['a word' => 'all', 'a pattern' => '*', 'a list' => [['x']]])->group('auth', 'sec', 'realtime');

it('works with the cookie of the web application, and only with its CSRF token', function () {
    AuthFlow::reset();
    AuthFlow::enforceCsrf();
    $world = rtWorld();
    AuthFlow::login($world['user']->email, 'password');
    $open = fn (bool $csrf) => AuthFlow::send('POST', '/api/v1/realtime/subscriptions', ['socket_id' => '1.2', 'project_id' => $world['project']], ['X-Tenant-ID' => $world['tenant']], withCsrf: $csrf);

    expect($open(true)->assertOk()->json('data'))->toBe(rtOpen($world, $world['project'], '1.2')->json('data'))
        ->and($open(false)->getStatusCode())->toBe(419);
})->group('auth', 'sec', 'realtime');

it('is for signed-in people who are active in the tenant they name', function () {
    $world = rtWorld();
    $other = rtWorld();
    $bot = Fx::integrationToken($world['tenant'], 'bot', null, 'secret-realtime');
    $as = fn (array $headers): int => rtOpen(['headers' => $headers])->getStatusCode();

    expect($as(['X-Tenant-ID' => $world['tenant']]))->toBe(401)
        ->and($as(['Authorization' => 'Bearer '.$bot.'|secret-realtime', 'X-Tenant-ID' => $world['tenant']]))->toBe(403)
        ->and($as(['X-Tenant-ID' => $other['tenant']] + $world['headers']))->toBe(403)
        ->and($as(array_diff_key($world['headers'], ['X-Tenant-ID' => 1])))->toBe(400);

    Fx::db()->table('tenant_users')->where('id', $world['tu'])->update(['status' => 'SUSPENDED']);
    expect($as($world['headers']))->toBe(403);
})->group('auth', 'tenant', 'sec', 'realtime');

it('gives somebody of two tenants different channels in each', function () {
    $world = rtWorld();
    $second = Fx::tenant();
    Fx::membership($second, (string) $world['user']->id);
    $there = ['headers' => ['X-Tenant-ID' => $second] + $world['headers']];

    $names = [rtOpen($world)->json('data.0.name'), rtOpen($there)->json('data.0.name')];
    expect($names[0])->toContain($world['tenant'])->toContain((string) rtKey($world['tenant']))
        ->and($names[1])->toContain($second)->toContain((string) rtKey($second))
        ->and($names[0])->not->toContain($second)
        ->and($names[1])->not->toContain($world['tenant'])
        ->and(rtKey($second))->not->toBe(rtKey($world['tenant']));
})->group('auth', 'tenant', 'sec', 'realtime');

it('keeps the key of the tenant until it is changed, for everybody in it', function () {
    $world = rtWorld();
    $colleague = ScopeFixtures::person($world['tenant'], null, []);
    $theirs = ['headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($colleague), 'X-Tenant-ID' => $world['tenant']]];

    expect(rtKey($world['tenant']))->toBeNull();
    rtOpen($world)->assertOk();
    $key = rtKey($world['tenant']);
    expect(rtOpen($theirs)->json('data.0.name'))->toContain($key)->and(rtOpen($world)->json('data.0.name'))->toContain($key)
        ->and(Fx::db()->table('realtime_channel_keys')->where('tenant_id', $world['tenant'])->count())->toBe(1);
})->group('auth', 'realtime');

it('uses the key another request made first at the same moment', function () {
    $world = rtWorld();
    $made = null;
    $seen = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$made, &$seen, $world): void {
        // After the first look at the empty table, before the insert.
        if (str_starts_with($sql, 'insert into "realtime_channel_keys"') && $seen++ === 0) {
            $made = Fx::channelKey($world['tenant']);
        }
    });

    $name = rtOpen($world)->assertOk()->json('data.0.name');
    expect($made)->toBeString()->and($name)->toContain($made);
})->group('auth', 'realtime');

// Whoever takes a right away changes the key in the same transaction (step 9.3). When that commits in the middle of a
// request, after the middleware found nothing wrong, the request must not come back with the new key.
it('signs nobody in to the new channels who lost their place while asking', function (string $what) {
    $world = rtWorld();
    $old = Fx::channelKey($world['tenant']);
    $new = (string) Str::uuid();
    rtBeforeKeyIsRead(fn () => Fx::db()->transaction(function () use ($world, $what, $new): void {
        match ($what) {
            'suspended' => Fx::db()->table('tenant_users')->where('id', $world['tu'])->update(['status' => 'SUSPENDED']),
            default => Fx::db()->table('project_members')->where('tenant_user_id', $world['tu'])->delete(),
        };
        Fx::db()->table('realtime_channel_keys')->where('tenant_id', $world['tenant'])->update(['channel_key' => $new]);
    }));

    // Suspended: refused even for their own channel. Out of the project: refused for the project.
    $response = rtOpen($world, $what === 'suspended' ? null : $world['project']);
    expect($response->getStatusCode())->toBe(403)
        ->and($response->getContent())->not->toContain('private-')
        ->and(rtKey($world['tenant']))->toBe($new)
        ->and($new)->not->toBe($old);
})->with(['suspended', 'out of the project'])->group('auth', 'sec', 'realtime');

it('counts the requests of a person, whatever they ask for', function () {
    config(['realtime.subscriptions_per_minute' => 2]);
    $world = rtWorld();
    $other = rtWorld();

    rtOpen($world)->assertOk();
    rtOpen($world, null, 'bad')->assertStatus(422);
    rtOpen($world)->assertStatus(429);
    rtOpen($other)->assertOk();
})->group('auth', 'sec', 'realtime');

it('takes nothing about a channel key from input', function () {
    expect((new ChannelKey)->getFillable())->toBe([]);
    $world = rtWorld();
    $forged = (string) Str::uuid();

    $name = Http::send('POST', '/api/v1/realtime/subscriptions', $world['headers'], [
        'socket_id' => '1.2', 'channel_key' => $forged, 'channel_name' => 'private-all', 'user_id' => $forged, 'tenant_id' => $forged,
    ])->assertOk()->json('data.0.name');
    expect($name)->not->toContain($forged)->and(rtKey($world['tenant']))->not->toBe($forged);
})->group('auth', 'sec', 'realtime');
