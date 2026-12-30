<?php

use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Identity\Infrastructure\Services\PasswordResetTokens;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\RealtimeAccess;
use App\Shared\Infrastructure\Cache\TenantCache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\ReverbServer;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;
use Tests\Support\WebSocketClient;

// Task P3-09, step 9.3: whoever loses access stops hearing the realtime channels, wherever the access is taken away.

const RL_ALL = ['tenant', 'user', 'project', 'project.tasks'];

beforeAll(fn () => ReverbServer::start());
afterAll(fn () => ReverbServer::stop());
beforeEach(fn () => ReverbServer::connect());

/**
 * Somebody in project P (through a role; as the owner of its workspace with $owns), and the owner of the tenant.
 *
 * @return array{tenant: string, ws: string, project: string, user: User, tu: string, role: string, employee: string, headers: array<string, string>, boss: array<string, string>}
 */
function rlWorld(bool $owns = false): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    $project = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    $employee = Fx::employee($tenant);
    $user = ScopeFixtures::person($tenant, $employee, ['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT']);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    Fx::workspaceMember($tenant, $ws, $tu, $owns ? 'OWNER' : 'MEMBER');
    if (! $owns) {
        Fx::projectMember($tenant, $project, $tu, 'MEMBER');
    }

    $boss = ScopeFixtures::person($tenant, null, []);
    Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $boss->id)->update(['is_owner' => true]);
    $bossTu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $boss->id)->value('id');
    Fx::workspaceMember($tenant, $ws, $bossTu, 'OWNER');
    $as = fn (User $who): array => ['Authorization' => 'Bearer '.ScopeFixtures::token($who), 'X-Tenant-ID' => $tenant];

    return compact('tenant', 'ws', 'project', 'user', 'tu', 'employee') + [
        'role' => (string) Fx::db()->table('user_roles')->where('user_id', $user->id)->value('role_id'),
        'headers' => $as($user), 'boss' => $as($boss),
    ];
}

/**
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function rlOpen(array $headers, string $socket, ?string $project): TestResponse
{
    return Http::send('POST', '/api/v1/realtime/subscriptions', $headers, ['socket_id' => $socket, 'project_id' => $project]);
}

/**
 * Connected, and let in to every channel there is for them.
 *
 * @param  array<string, string>  $headers
 * @return array{client: WebSocketClient, channels: array<string, string>} type => name
 */
function rlListen(array $headers, ?string $project): array
{
    $client = new WebSocketClient;
    $channels = [];
    foreach (rlOpen($headers, $client->socketId, $project)->assertOk()->json('data') as $channel) {
        $client->subscribe($channel['name'], ['auth' => $channel['auth'], 'channel_data' => $channel['channel_data']]);
        expect($client->next()['event'])->toBe('pusher_internal:subscription_succeeded');
        $channels[$channel['type']] = $channel['name'];
    }

    return compact('client', 'channels');
}

function rlKey(string $tenant): ?string
{
    return Fx::db()->table('realtime_channel_keys')->where('tenant_id', $tenant)->value('channel_key');
}

/**
 * @param  array<mixed>  $w  what rlWorld() gives
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function rlBoss(array $w, string $method, string $path, array $body = []): TestResponse
{
    return Http::send($method, '/api/v1/'.$path, $w['boss'], $body);
}

/** @return array<string, mixed> the event everybody left behind on the old channels gets */
function rlMoved(string $channel): array
{
    return ['event' => 'channel.rotated', 'channel' => $channel, 'data' => []];
}

/** Every place that takes access away: how, whether as the owner of the workspace, and what the person gets when they ask again. */
dataset('losses', [
    'suspended by hand' => [fn (array $w) => rlBoss($w, 'POST', "members/{$w['user']->id}/suspend")->assertOk(), false, 403],
    'their employee left' => [fn (array $w) => rlBoss($w, 'POST', "employees/{$w['employee']}/status", ['status' => 'TERMINATED'])->assertOk(), false, 403],
    'out of the tenant' => [fn (array $w) => expect(Artisan::call('e2e:revoke-membership', ['email' => $w['user']->email, 'slug' => Fx::db()->table('tenants')->where('id', $w['tenant'])->value('slug')]))->toBe(0), false, 403],
    'out of the project' => [fn (array $w) => rlBoss($w, 'DELETE', "projects/{$w['project']}/members/{$w['user']->id}")->assertNoContent(), false, 403],
    'out of the workspace' => [fn (array $w) => rlBoss($w, 'DELETE', "project-workspaces/{$w['ws']}/members/{$w['user']->id}")->assertNoContent(), false, 403],
    'out of the workspace they own' => [fn (array $w) => rlBoss($w, 'DELETE', "project-workspaces/{$w['ws']}/members/{$w['user']->id}")->assertNoContent(), true, 403],
    'no longer owner of the workspace' => [fn (array $w) => rlBoss($w, 'PATCH', "project-workspaces/{$w['ws']}/members/{$w['user']->id}", ['role' => 'MEMBER'])->assertOk(), true, 403],
    'project deleted' => [fn (array $w) => rlBoss($w, 'DELETE', "projects/{$w['project']}")->assertNoContent(), false, 404],
    'role taken from them' => [fn (array $w) => rlBoss($w, 'PUT', "members/{$w['user']->id}/roles", ['roles' => []])->assertOk(), false, 403],
    'permission taken from the role' => [fn (array $w) => rlBoss($w, 'PUT', "roles/{$w['role']}/permissions", ['permissions' => [['code' => 'project.view', 'data_scope' => 'PARTICIPANT']]])->assertOk(), false, ['tenant', 'user', 'project']],
    'permission narrowed to their own' => [fn (array $w) => rlBoss($w, 'PUT', "roles/{$w['role']}/permissions", ['permissions' => [['code' => 'project.view', 'data_scope' => 'PARTICIPANT'], ['code' => 'task.view', 'data_scope' => 'OWN']]])->assertOk(), false, ['tenant', 'user', 'project']],
    'role deleted with who holds it' => [fn (array $w) => TenantRun::as($w['tenant'], fn () => Role::query()->whereKey($w['role'])->sole()->delete()), false, 403],
]);

it('moves the channels away from who lost access, and tells who is left to ask again', function (Closure $lose, bool $owns, int|array $then) {
    $w = rlWorld($owns);
    ['client' => $client, 'channels' => $old] = rlListen($w['headers'], $w['project']);
    ['client' => $boss, 'channels' => $bossOld] = rlListen($w['boss'], $w['project']);
    expect(array_keys($old))->toBe(RL_ALL);
    $before = rlKey($w['tenant']);

    $lose($w);

    $key = (string) rlKey($w['tenant']);
    $asked = rlOpen($w['headers'], '1.2', $w['project']);
    expect($key)->not->toBe($before)
        ->and($boss->next())->toBe(rlMoved($bossOld['tenant']));
    if (is_int($then)) {
        expect($asked->getStatusCode())->toBe($then)->and($asked->getContent())->not->toContain($key);
    } else {
        expect(array_column((array) $asked->assertOk()->json('data'), 'type'))->toBe($then)
            ->and($client->next())->toBe(rlMoved($old['tenant']));
    }

    // Nothing that is published from now on is on a channel they were let in to.
    $new = rlOpen($w['boss'], '1.2', null)->assertOk()->json('data.0.name');
    expect($new)->toContain($key)->and(array_values($old))->not->toContain($new);
})->with('losses')->group('auth', 'sec', 'realtime');

it('ends the connections of who is out of the tenant, and only theirs', function (Closure $lose) {
    $w = rlWorld();
    ['client' => $client] = rlListen($w['headers'], $w['project']);
    ['client' => $boss, 'channels' => $old] = rlListen($w['boss'], null);

    $lose($w);

    expect($client->isClosed())->toBeTrue()->and($boss->next())->toBe(rlMoved($old['tenant']))->and($boss->isClosed(0.3))->toBeFalse();
})->with([
    'suspended' => [fn (array $w) => rlBoss($w, 'POST', "members/{$w['user']->id}/suspend")->assertOk()],
    'employee left' => [fn (array $w) => rlBoss($w, 'POST', "employees/{$w['employee']}/status", ['status' => 'TERMINATED'])->assertOk()],
    'removed' => [fn (array $w) => TenantRun::as($w['tenant'], fn () => TenantUser::query()->whereKey($w['tu'])->sole()->delete())],
])->group('auth', 'sec', 'realtime');

it('moves the channels when the ownership of the tenant is taken away', function () {
    $w = rlWorld();
    $before = Fx::channelKey($w['tenant']);
    TenantRun::as($w['tenant'], fn () => TenantUser::query()->where('is_owner', true)->sole()->forceFill(['is_owner' => false])->save());

    expect(rlKey($w['tenant']))->not->toBe($before);
})->group('auth', 'sec', 'realtime');

it('ends the connections of who signs a device out, and lets the others be', function (Closure $signOut) {
    AuthFlow::reset();
    $w = rlWorld();
    ['client' => $client] = rlListen($w['headers'], null);
    ['client' => $boss] = rlListen($w['boss'], null);
    $key = rlKey($w['tenant']);

    $signOut($w);

    expect($client->isClosed())->toBeTrue()->and($boss->rest())->toBe([])->and($boss->isClosed(0.1))->toBeFalse()
        ->and(rlKey($w['tenant']))->toBe($key);
})->with([
    'with the token' => [fn (array $w) => Http::send('POST', '/api/v1/auth/logout', $w['headers'])->assertNoContent()],
    'with the cookie' => [function (array $w) {
        AuthFlow::login($w['user']->email, 'password');
        AuthFlow::send('POST', '/api/v1/auth/logout')->assertNoContent();
    }],
    'by revoking the token' => [fn (array $w) => Http::send('DELETE', '/api/v1/auth/tokens/'.explode('|', substr($w['headers']['Authorization'], 7))[0], $w['headers'])->assertNoContent()],
    'by signing in again on the device' => [fn (array $w) => ScopeFixtures::token($w['user'])],
    'by a new password' => [function (array $w) {
        $token = app(PasswordResetTokens::class)->issue((string) $w['user']->id);
        Http::send('POST', '/api/v1/auth/reset-password', [], ['email' => $w['user']->email, 'token' => $token, 'password' => 'a brand new password', 'password_confirmation' => 'a brand new password'])->assertSuccessful();
    }],
])->group('auth', 'sec', 'realtime');

it('leaves the channels where they are when nobody loses anything', function (Closure $do) {
    $w = rlWorld();
    $key = Fx::channelKey($w['tenant']);
    $do($w);

    expect(rlKey($w['tenant']))->toBe($key);
})->with([
    'a role more' => [fn (array $w) => rlBoss($w, 'PUT', "members/{$w['user']->id}/roles", ['roles' => [$w['role'], Fx::role($w['tenant'], 'extra')]])->assertOk()],
    'a permission more' => [fn (array $w) => rlBoss($w, 'PUT', "roles/{$w['role']}/permissions", ['permissions' => [
        ['code' => 'project.view', 'data_scope' => 'PARTICIPANT'], ['code' => 'task.view', 'data_scope' => 'PARTICIPANT'], ['code' => 'task.create', 'data_scope' => 'PARTICIPANT'],
    ]])->assertOk()],
    'a role renamed' => [fn (array $w) => rlBoss($w, 'PATCH', "roles/{$w['role']}", ['name' => 'Other'])->assertOk()],
    'another role in the project' => [fn (array $w) => rlBoss($w, 'PATCH', "projects/{$w['project']}/members/{$w['user']->id}", ['role' => 'VIEWER'])->assertOk()],
    'made owner of the workspace' => [fn (array $w) => rlBoss($w, 'PATCH', "project-workspaces/{$w['ws']}/members/{$w['user']->id}", ['role' => 'OWNER'])->assertOk()],
    'project archived' => [fn (array $w) => rlBoss($w, 'POST', "projects/{$w['project']}/archive")->assertOk()],
    'let back in' => [function (array $w) {
        Fx::db()->table('tenant_users')->where('id', $w['tu'])->update(['status' => 'SUSPENDED']);
        rlBoss($w, 'POST', "members/{$w['user']->id}/reactivate")->assertOk();
    }],
    'an invitation withdrawn' => [function (array $w) {
        $invited = User::factory()->create();
        $tu = Fx::membership($w['tenant'], (string) $invited->id, 'INVITED');
        TenantRun::as($w['tenant'], fn () => TenantUser::query()->whereKey($tu)->sole()->delete());
    }],
    'refused' => [fn (array $w) => rlBoss($w, 'PUT', "members/{$w['user']->id}/roles", ['roles' => [(string) Str::uuid()]])->assertStatus(422)],
])->group('auth', 'realtime');

it('moves the channels of no other tenant', function () {
    $w = rlWorld();
    $other = rlWorld();
    ['client' => $there] = rlListen($other['headers'], $other['project']);
    $key = rlKey($other['tenant']);
    rlBoss($w, 'POST', "members/{$w['user']->id}/suspend")->assertOk();

    expect(rlKey($other['tenant']))->toBe($key)->and($there->rest())->toBe([]);
})->group('auth', 'tenant', 'sec', 'realtime');

it('moves the channels and says so once, however much is taken away at once', function () {
    $w = rlWorld();
    Fx::projectMember($w['tenant'], Fx::project($w['tenant'], $w['ws'], 'Q', 'ACTIVE'), $w['tu'], 'MEMBER');
    ['client' => $boss, 'channels' => $old] = rlListen($w['boss'], null);
    $moves = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$moves): void {
        $moves += (int) str_starts_with($sql, 'update "realtime_channel_keys"');
    });
    rlBoss($w, 'DELETE', "project-workspaces/{$w['ws']}/members/{$w['user']->id}")->assertNoContent();

    expect($moves)->toBe(1)->and($boss->next())->toBe(rlMoved($old['tenant']))->and($boss->rest())->toBe([]);
})->group('auth', 'realtime');

// Rights that come from roles are cached, and the cache is told after the commit. A request in between is judged by the old
// cache and gets the key made in the transaction, so that one must not last.
it('moves the channels once more after the permission cache was told, when a role is taken away', function () {
    $w = rlWorld();
    ['client' => $boss, 'channels' => $old] = rlListen($w['boss'], null);
    $version = fn () => TenantRun::as($w['tenant'], fn () => app(TenantCache::class)->get('authz:version'));
    $before = $version();
    $between = [];
    DB::connection()->beforeExecuting(function (string $sql) use (&$between, $w): void {
        if (str_starts_with($sql, 'update "realtime_channel_keys"')) {
            $between[] = ['version' => app(TenantCache::class)->get('authz:version'), 'key' => rlKey($w['tenant'])];
        }
    });
    rlBoss($w, 'PUT', "members/{$w['user']->id}/roles", ['roles' => []])->assertOk();

    expect($between)->toHaveCount(2)
        ->and($between[0]['version'])->toBe($before)
        ->and($between[1]['version'])->not->toBe($before)
        ->and(array_unique([$between[0]['key'], $between[1]['key'], rlKey($w['tenant'])]))->toHaveCount(3)
        // Also told: whoever was let in to the channels in between.
        ->and($boss->next())->toBe(rlMoved($old['tenant']));
})->group('auth', 'sec', 'realtime');

it('replaces the first key also when another request makes it at that moment', function () {
    $w = rlWorld();
    $made = null;
    DB::connection()->beforeExecuting(function (string $sql) use (&$made, $w): void {
        if ($made === null && str_starts_with($sql, 'insert into "realtime_channel_keys"')) {
            $made = Fx::channelKey($w['tenant']);
        }
    });
    rlBoss($w, 'POST', "members/{$w['user']->id}/suspend")->assertOk();

    expect($made)->toBeString()->and(rlKey($w['tenant']))->toBeString()->and(rlKey($w['tenant']))->not->toBe($made);
})->group('auth', 'sec', 'realtime');

it('takes nothing away when the channels cannot be moved, and works on afterwards', function () {
    $w = rlWorld();
    $key = Fx::channelKey($w['tenant']);
    $fail = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$fail): void {
        if ($fail && str_starts_with($sql, 'update "realtime_channel_keys"')) {
            $fail = false;
            throw new RuntimeException('no');
        }
    });
    $status = fn () => Fx::db()->table('tenant_users')->where('id', $w['tu'])->value('status');

    expect(rlBoss($w, 'POST', "members/{$w['user']->id}/suspend")->getStatusCode())->toBe(500)
        ->and($status())->toBe('ACTIVE')->and(rlKey($w['tenant']))->toBe($key)
        ->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
    rlBoss($w, 'POST', "members/{$w['user']->id}/suspend")->assertOk();
    expect($status())->toBe('SUSPENDED')->and(rlKey($w['tenant']))->not->toBe($key);
})->group('auth', 'sec', 'realtime');

it('forgets what was rolled back', function () {
    $w = rlWorld();
    $key = Fx::channelKey($w['tenant']);
    expect(fn () => TenantRun::as($w['tenant'], function (): void {
        app(RealtimeAccess::class)->rolesNarrowed();
        throw new RuntimeException('no');
    }))->toThrow(RuntimeException::class);
    TenantRun::as($w['tenant'], fn () => null);

    expect(rlKey($w['tenant']))->toBe($key);
})->group('auth', 'realtime');

it('takes access away also when the realtime server is down, and reports that', function () {
    $w = rlWorld();
    $key = Fx::channelKey($w['tenant']);
    config(['broadcasting.connections.reverb.options.port' => 1]);
    Broadcast::purge('reverb');
    Exceptions::fake();

    rlBoss($w, 'POST', "members/{$w['user']->id}/suspend")->assertOk();
    expect(rlKey($w['tenant']))->not->toBe($key)
        ->and(Fx::db()->table('tenant_users')->where('id', $w['tu'])->value('status'))->toBe('SUSPENDED');
    Exceptions::assertReportedCount(2); // the end of their connections, and the word to the others
})->group('auth', 'sec', 'realtime');

it('refuses to be told outside the transaction of a tenant', function () {
    expect(fn () => app(RealtimeAccess::class)->narrowed())->toThrow(LogicException::class);
})->group('auth', 'realtime');
