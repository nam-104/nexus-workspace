<?php

use App\Modules\Notification\Infrastructure\Jobs\AnnounceNotifications;
use App\Modules\Notification\Infrastructure\Jobs\TakeNotificationsForEmail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P3-10, step 10.4: the command that tells people of their tasks that are due tomorrow.

beforeEach(function () {
    Queue::fake([AnnounceNotifications::class, TakeNotificationsForEmail::class]);
    Carbon::setTestNow('2027-03-09 01:00:00'); // 8:00 on the 9th in Ho Chi Minh City
});
afterEach(fn () => Carbon::setTestNow());

/**
 * @param  array<string, string>  $grants
 * @return array{tenant: string, ws: string, p: string, me: string, tu: string}
 */
function ndWorld(array $grants = ['task.view' => 'PARTICIPANT']): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    $p = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    Fx::projectMember($tenant, $p, $tu, 'MEMBER');

    return ['tenant' => $tenant, 'ws' => $ws, 'p' => $p, 'me' => (string) $user->id, 'tu' => $tu];
}

/**
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $columns
 */
function ndTask(array $w, array $columns = []): string
{
    return Fx::task($w['tenant'], $w['p'], ['assignee_tenant_user_id' => $w['tu'], 'due_date' => '2027-03-10', ...$columns]);
}

/** @param  array<string, string>  ...$worlds */
function ndRun(array ...$worlds): int
{
    return Artisan::call('notifications:remind-due-tasks', ['--tenant' => array_column($worlds, 'tenant')]);
}

/**
 * @param  array<string, string>  $w
 * @return list<array{string, string, string|null, string|null}> task, due date, actor, who
 */
function ndTold(array $w): array
{
    return array_values(Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->where('type', 'task_due')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (stdClass $row): array => [$row->task_id, $row->due_date, $row->actor_id, $row->tenant_user_id])->all());
}

it('tells the assignee once of a task due tomorrow, and again when it is moved to another date', function () {
    $w = ndWorld();
    $task = ndTask($w);
    ndTask($w, ['due_date' => '2027-03-09']);
    ndTask($w, ['due_date' => '2027-03-11']);
    ndTask($w, ['due_date' => null]);
    ndTask($w, ['assignee_tenant_user_id' => null]);
    expect(ndRun($w))->toBe(0)->and(ndRun($w))->toBe(0)->and(ndTold($w))->toBe([[$task, '2027-03-10', null, $w['tu']]]);
    Queue::assertPushedTimes(AnnounceNotifications::class, 1);
    Queue::assertPushedTimes(TakeNotificationsForEmail::class, 1);
    Queue::assertPushed(TakeNotificationsForEmail::class, fn (TakeNotificationsForEmail $job): bool => [$job->userId, $job->membershipId] === [$w['me'], $w['tu']]);

    Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->delete();
    Fx::notification($w['tenant'], $w['tu'], $w['p'], ['type' => 'task_due', 'task_id' => $task, 'due_date' => '2027-03-10']);
    Fx::db()->table('tasks')->where('id', $task)->update(['due_date' => '2027-03-20']);
    Carbon::setTestNow('2027-03-19 01:00:00');
    ndRun($w);
    expect(array_column(ndTold($w), 1))->toBe(['2027-03-10', '2027-03-20']);
})->group('auth');

it('goes by the calendar of the configured time zone', function (string $now, bool $told) {
    $w = ndWorld();
    ndTask($w);
    Carbon::setTestNow($now);
    ndRun($w);

    expect(ndTold($w) !== [])->toBe($told);
})->with(['last minute of the 8th there' => ['2027-03-08 16:59:59', false], 'the 9th there, the 8th in UTC' => ['2027-03-08 17:00:00', true], 'the 10th there, the 9th in UTC' => ['2027-03-09 17:00:00', false]])->group('auth');

it('does not tell of what is no work any more or not theirs to see', function (Closure $change) {
    $w = ndWorld();
    $w['t'] = ndTask($w);
    $change($w);

    expect(ndRun($w))->toBe(0)->and(ndTold($w))->toBe([]);
})->with([
    'done' => [fn (array $w) => Fx::db()->table('tasks')->where('id', $w['t'])->update(['status' => 'DONE', 'column_id' => Fx::columnOf($w['p'], 'DONE')])],
    'cancelled' => [fn (array $w) => Fx::db()->table('tasks')->where('id', $w['t'])->update(['status' => 'CANCELLED', 'column_id' => Fx::columnOf($w['p'], 'CANCELLED')])],
    'deleted' => [fn (array $w) => Fx::db()->table('tasks')->where('id', $w['t'])->update(['deleted_at' => Carbon::now()])],
    'project deleted' => [fn (array $w) => Fx::db()->table('projects')->where('id', $w['p'])->update(['deleted_at' => Carbon::now()])],
    'project archived' => [fn (array $w) => Fx::db()->table('projects')->where('id', $w['p'])->update(['status' => 'ARCHIVED', 'status_before_archive' => 'ACTIVE'])],
    'out of the project' => [fn (array $w) => Fx::db()->table('project_members')->where('tenant_user_id', $w['tu'])->delete()],
    'membership suspended' => [fn (array $w) => Fx::db()->table('tenant_users')->where('id', $w['tu'])->update(['status' => 'SUSPENDED'])],
    'without a role' => [fn (array $w) => Fx::db()->table('user_roles')->where('tenant_id', $w['tenant'])->where('user_id', $w['me'])->delete()],
    'both channels off' => [fn (array $w) => Fx::notificationPreference($w['tenant'], $w['tu'], 'task_due', false, false)],
])->group('auth', 'scope', 'sec');

it('does not tell of a deleted project even who sees every task of the tenant', function () {
    $w = ndWorld(['task.view' => 'TENANT']);
    ndTask($w);
    Fx::db()->table('projects')->where('id', $w['p'])->update(['deleted_at' => Carbon::now()]);

    expect(ndRun($w))->toBe(0)->and(ndTold($w))->toBe([]);
})->group('auth', 'scope');

it('tells who sees only their own tasks', function () {
    $w = ndWorld(['task.view' => 'OWN']);
    $task = ndTask($w);
    ndRun($w);

    expect(array_column(ndTold($w), 0))->toBe([$task]);
})->group('auth', 'scope');

it('keeps the tenants apart', function () {
    [$a, $b, $c] = [ndWorld(), ndWorld(), ndWorld()];
    [$ofA, $ofB] = [ndTask($a), ndTask($b)];
    ndTask($c);
    ndRun($a, $b);

    expect(array_column(ndTold($a), 0))->toBe([$ofA])->and(array_column(ndTold($b), 0))->toBe([$ofB])->and(ndTold($c))->toBe([]);
})->group('auth', 'tenant');
