<?php

use App\Modules\Notification\Infrastructure\Jobs\SendNotificationEmail;
use App\Modules\Notification\Infrastructure\Jobs\TakeNotificationsForEmail;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\Mailbox;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P3-10, step 10.5: attempts to read, change or cause notifications that are not one's own.

const NX_MAY = ['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT', 'task.update' => 'PARTICIPANT', 'comment.create' => 'TENANT'];

/**
 * Tenants A and B, each with project P and task T. eve is in both, vic only in A; each has one notification in each.
 *
 * @return array{a: array<string, string>, b: array<string, string>, eve: string, token: string, vic: string}
 */
function nxWorld(): array
{
    $w = [];
    foreach (['a', 'b'] as $name) {
        $tenant = Fx::tenant();
        $p = Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE');
        $w[$name] = ['tenant' => $tenant, 'p' => $p, 't' => Fx::task($tenant, $p, ['title' => "Secret {$name}"])];
    }
    $eve = ScopeFixtures::person($w['a']['tenant'], null, NX_MAY);
    $vic = ScopeFixtures::person($w['a']['tenant'], null, NX_MAY);
    $w['a']['eve'] = nxMembership($w['a']['tenant'], (string) $eve->id);
    $w['a']['vic'] = nxMembership($w['a']['tenant'], (string) $vic->id);
    $w['b']['eve'] = Fx::membership($w['b']['tenant'], (string) $eve->id);
    Fx::db()->table('tenant_users')->where('id', $w['b']['eve'])->update(['is_owner' => true]);
    $notify = function (array $in, string $membership): string {
        Fx::projectMember($in['tenant'], $in['p'], $membership, 'MEMBER');

        return Fx::notification($in['tenant'], $membership, $in['p'], ['task_id' => $in['t'], 'created_at' => Carbon::now()->subHour()]);
    };
    $w['a']['of_eve'] = $notify($w['a'], $w['a']['eve']);
    $w['a']['of_vic'] = $notify($w['a'], $w['a']['vic']);
    $w['b']['of_eve'] = $notify($w['b'], $w['b']['eve']);

    return ['a' => $w['a'], 'b' => $w['b'], 'eve' => (string) $eve->id, 'token' => ScopeFixtures::token($eve), 'vic' => (string) $vic->id];
}

function nxMembership(string $tenant, string $user): string
{
    return (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user)->value('id');
}

/**
 * As eve.
 *
 * @param  array<mixed>  $w
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function nxDo(array $w, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, '/api/v1/'.$uri, ['Authorization' => 'Bearer '.$w['token'], 'X-Tenant-ID' => $tenant], $body);
}

/** @return list<string> the ids of those that were read */
function nxRead(): array
{
    return array_values(Fx::db()->table('notifications')->whereNotNull('read_at')->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
}

it('keeps the two workspaces of one person apart', function () {
    $w = nxWorld();
    expect(nxDo($w, $w['a']['tenant'], 'GET', 'notifications')->assertOk()->json('data.*.id'))->toBe([$w['a']['of_eve']]);
    nxDo($w, $w['a']['tenant'], 'POST', "notifications/{$w['b']['of_eve']}/read")->assertNotFound();
    nxDo($w, $w['a']['tenant'], 'POST', 'notifications/read-all')->assertSuccessful();

    expect(array_intersect(nxRead(), [$w['a']['of_vic'], $w['b']['of_eve']]))->toBe([])->and(nxRead())->toContain($w['a']['of_eve']);
})->group('sec', 'tenant');

it('takes no person, workspace or list from the body', function () {
    $w = nxWorld();
    $forged = ['tenant_id' => $w['b']['tenant'], 'tenant_user_id' => $w['a']['vic'], 'user_id' => $w['vic'], 'ids' => [$w['a']['of_vic'], $w['b']['of_eve']]];
    nxDo($w, $w['a']['tenant'], 'POST', 'notifications/read-all', $forged);
    nxDo($w, $w['a']['tenant'], 'PATCH', 'notification-preferences', ['type' => 'task_assigned', 'by_email' => false, ...$forged]);

    expect(array_intersect(nxRead(), [$w['a']['of_vic'], $w['b']['of_eve']]))->toBe([])
        ->and(Fx::db()->table('notification_preferences')->whereIn('tenant_user_id', [$w['a']['vic'], $w['b']['eve']])->count())->toBe(0);
})->group('sec', 'tenant');

it('refuses a workspace the caller is not in', function (string $method, string $uri) {
    $w = nxWorld();
    $c = Fx::tenant();
    nxDo($w, $c, $method, $uri, ['type' => 'task_due', 'in_app' => false])->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
})->with([
    ['GET', 'notifications'], ['GET', 'notifications/unread-count'], ['POST', 'notifications/read-all'], ['GET', 'notification-preferences'], ['PATCH', 'notification-preferences'],
])->group('sec', 'tenant');

it('treats SQL as a value it does not know', function (string $method, string $uri, array $body) {
    $w = nxWorld();
    expect(nxDo($w, $w['a']['tenant'], $method, $uri, $body)->status())->toBeIn([400, 404, 422])->and(nxRead())->toBe([])
        ->and(Fx::db()->table('notifications')->whereIn('tenant_id', [$w['a']['tenant'], $w['b']['tenant']])->count())->toBe(3);
})->with([
    'filter' => ['GET', 'notifications?filter[unread]='.rawurlencode("true' OR '1'='1"), []],
    'cursor' => ['GET', 'notifications?cursor='.rawurlencode("' OR '1'='1"), []],
    'id' => ['POST', 'notifications/'.rawurlencode("' OR '1'='1").'/read', []],
    'type' => ['PATCH', 'notification-preferences', ['type' => "task_due'; DROP TABLE notifications;--", 'in_app' => false]],
])->group('sec');

it('tells nobody outside of the project or of the workspace, however they are mentioned', function () {
    Queue::fake([TakeNotificationsForEmail::class]);
    $w = nxWorld();
    Fx::db()->table('notifications')->delete();
    $outside = (string) ScopeFixtures::person($w['a']['tenant'], null, NX_MAY)->id; // in A, not in P
    $stranger = (string) ScopeFixtures::person($w['b']['tenant'], null, NX_MAY)->id; // in B
    nxDo($w, $w['a']['tenant'], 'POST', "tasks/{$w['a']['t']}/comments", ['body' => "@{{$outside}} @{{$stranger}} @{{$w['eve']}} @{not-an-id}"]);
    nxDo($w, $w['a']['tenant'], 'PATCH', "tasks/{$w['a']['t']}", ['assignee_id' => $stranger]);

    expect(Fx::db()->table('notifications')->count())->toBe(0);
    Queue::assertNothingPushed();
})->group('sec', 'tenant', 'scope');

it('sends nothing for a job that names a person or notifications of another workspace', function () {
    $w = nxWorld();
    // In workspace A, about what is in B; and to eve what is vic's.
    TenantRun::as($w['a']['tenant'], function () use ($w): void {
        $jobs = app(Dispatcher::class);
        $jobs->dispatch(new TakeNotificationsForEmail($w['eve'], $w['b']['eve']));
        $jobs->dispatch(new SendNotificationEmail($w['eve'], $w['b']['eve'], [$w['b']['of_eve']]));
        $jobs->dispatch(new SendNotificationEmail($w['eve'], $w['a']['eve'], [$w['b']['of_eve'], $w['a']['of_vic']]));
        $jobs->dispatch(new SendNotificationEmail($w['eve'], $w['a']['vic'], [$w['a']['of_vic']]));
    });

    expect(Mailbox::sent())->toBe([])->and(Fx::db()->table('notifications')->whereNotNull('email_taken_at')->count())->toBe(0);
})->group('sec', 'tenant');

it('makes one email of a task thrown back and forth, not one for each time', function () {
    Queue::fake([TakeNotificationsForEmail::class]);
    $w = nxWorld();
    foreach (range(1, 10) as $i) {
        nxDo($w, $w['a']['tenant'], 'PATCH', "tasks/{$w['a']['t']}", ['assignee_id' => $w['vic']])->assertOk();
        nxDo($w, $w['a']['tenant'], 'PATCH', "tasks/{$w['a']['t']}", ['assignee_id' => null])->assertOk();
    }
    Queue::assertPushedTimes(TakeNotificationsForEmail::class, 10);
    TenantRun::as($w['a']['tenant'], function () use ($w): void {
        for ($i = 0; $i < 10; $i++) {
            app()->call([new TakeNotificationsForEmail($w['vic'], $w['a']['vic']), 'handle']);
        }
    });

    expect(Mailbox::sent())->toHaveCount(1)->and(substr_count(Mailbox::body(Mailbox::sent()[0]), 'gave you the task') + substr_count(Mailbox::body(Mailbox::sent()[0]), 'You were given'))->toBe(11);
})->group('sec');
