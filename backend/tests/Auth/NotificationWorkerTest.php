<?php

use App\Modules\Notification\Infrastructure\Jobs\TakeNotificationsForEmail;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;
use Tests\Support\Http;
use Tests\Support\MailServer;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P3-10, step 10.5: notifications and their emails through real queue:work processes and a real mail server: several
// tenants at once, the same job more than once, and workers and mail servers that go away.

beforeEach(function () {
    nwMail(new: true);
    config(['queue.default' => 'redis', 'queue.connections.redis.queue' => nwQueue(new: true)]);
});
afterEach(function () {
    nwMail()->forget();
    foreach (['', ':notify', ':reserved', ':delayed'] as $part) {
        Redis::connection()->del('queues:'.nwQueue().$part);
    }
});

/** The mail server of this test, which is not started yet. */
function nwMail(bool $new = false): MailServer
{
    /** @var MailServer|null $mail */
    static $mail = null;

    return $mail = $new || $mail === null ? new MailServer : $mail;
}

/** The Redis queue of this test alone. */
function nwQueue(bool $new = false): string
{
    static $queue = '';

    return $queue = $new ? 'notification-test-'.bin2hex(random_bytes(6)) : (string) $queue;
}

/** @param  list<string>|null  $command  a worker that stops when there is nothing left to do, unless told otherwise */
function nwProcess(?array $command = null): Process
{
    return (new Process([PHP_BINARY, 'artisan', ...($command ?? ['queue:work', 'redis', '--queue='.nwQueue(), '--stop-when-empty', '--sleep=0'])], base_path(), [
        'APP_ENV' => 'testing', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'DB_URL' => '',
        'QUEUE_CONNECTION' => 'redis', 'REDIS_QUEUE' => nwQueue(), 'QUEUE_FAILED_DRIVER' => 'null', 'CACHE_STORE' => 'array', 'REDIS_CLIENT' => 'predis',
        'LOG_CHANNEL' => 'null', 'BROADCAST_CONNECTION' => 'null',
        'MAIL_MAILER' => 'smtp', 'MAIL_URL' => 'null', 'MAIL_SCHEME' => 'smtp', 'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => (string) nwMail()->port, 'MAIL_USERNAME' => '', 'MAIL_PASSWORD' => '',
    ]))->setTimeout(60);
}

/**
 * Runs them all at once to the end.
 *
 * @param  list<Process>  $processes
 */
function nwRun(array $processes): void
{
    foreach ($processes as $process) {
        $process->start();
    }
    foreach ($processes as $process) {
        expect($process->wait())->toBe(0, $process->getOutput().$process->getErrorOutput());
    }
}

/** The jobs that wait for a time, or for the return of a worker, wait no longer. Returns how many there were. */
function nwPassTime(string $part = 'delayed'): int
{
    $queue = nwQueue();
    $jobs = Redis::connection()->zrange("queues:{$queue}:{$part}", 0, -1);
    foreach ($jobs as $job) {
        Redis::connection()->zadd("queues:{$queue}:{$part}", 1, $job);
    }

    return count($jobs);
}

function nwLeft(): int
{
    $queue = nwQueue();

    return (int) Redis::connection()->llen("queues:{$queue}") + (int) Redis::connection()->zcard("queues:{$queue}:delayed") + (int) Redis::connection()->zcard("queues:{$queue}:reserved");
}

/**
 * Project P of a new tenant with a task of a title of its own, and a boss who may do everything.
 *
 * @return array{tenant: string, p: string, t: string, title: string, headers: array<string, string>}
 */
function nwWorld(string $name): array
{
    $tenant = Fx::tenant();
    Fx::db()->table('tenants')->where('id', $tenant)->update(['name' => "Workspace {$name}"]);
    $p = Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE');
    $boss = ScopeFixtures::person($tenant, null, ['project.view' => 'TENANT', 'task.view' => 'TENANT', 'task.update' => 'TENANT', 'comment.create' => 'TENANT']);
    $t = Fx::task($tenant, $p, ['title' => "Title of {$name}", 'created_by' => $boss->id]);

    return ['tenant' => $tenant, 'p' => $p, 't' => $t, 'title' => "Title of {$name}", 'headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($boss), 'X-Tenant-ID' => $tenant]];
}

/**
 * A MEMBER of P who sees all of it.
 *
 * @param  array{tenant: string, p: string}  $w
 * @return array{id: string, tu: string, mail: string}
 */
function nwMember(array $w): array
{
    $user = ScopeFixtures::person($w['tenant'], null, ['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT']);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $w['tenant'])->where('user_id', $user->id)->value('id');
    Fx::projectMember($w['tenant'], $w['p'], $tu, 'MEMBER');

    return ['id' => (string) $user->id, 'tu' => $tu, 'mail' => (string) $user->email];
}

/** @param  array{tenant: string}  $w */
function nwAge(array $w): void
{
    Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->update(['created_at' => Carbon::now()->subMinutes(11)]);
}

it('sends each person one email of their own tenant, however many workers and jobs there are', function () {
    nwMail()->start();
    $worlds = $people = [];
    foreach (['A', 'B', 'C'] as $name) {
        $worlds[$name] = nwWorld($name);
        $people[$name] = [nwMember($worlds[$name]), nwMember($worlds[$name])];
    }
    // Somebody who is in A and in B.
    $both = $people['A'][0];
    $inB = Fx::membership($worlds['B']['tenant'], $both['id']);
    Fx::db()->table('tenant_users')->where('id', $inB)->update(['is_owner' => true]);
    Fx::projectMember($worlds['B']['tenant'], $worlds['B']['p'], $inB, 'MEMBER');
    $people['B'][] = $both;

    foreach (range(1, 4) as $round) {
        foreach ($worlds as $name => $w) {
            Http::send('POST', "/api/v1/tasks/{$w['t']}/comments", $w['headers'], ['body' => implode(' ', array_map(fn (array $one): string => "@{{$one['id']}}", $people[$name]))])->assertCreated();
        }
    }
    // Nothing is sent before its time.
    nwRun([nwProcess()]);
    expect(nwMail()->taken())->toBe([]);

    array_map(nwAge(...), $worlds);
    expect(nwPassTime())->toBe(4 * 7); // one job for each notification
    $workers = array_map(fn (): Process => nwProcess(), range(1, 4));
    nwRun($workers);

    // More than one of them had work to do, or this says nothing about several at once.
    expect(count(array_filter($workers, fn (Process $worker): bool => str_contains($worker->getOutput(), 'ForEmail'))))->toBeGreaterThan(1)->and(nwLeft())->toBe(0);
    $got = [];
    foreach (nwMail()->taken() as $mail) {
        expect($mail['to'])->toHaveCount(1)->and(preg_match_all('/Workspace ([ABC]):/', $mail['raw'], $workspace))->toBe(1);
        $name = $workspace[1][0];
        // Four of that tenant and nothing of another.
        expect(substr_count($mail['raw'], "in a comment on P-1 Title of {$name}"))->toBe(4)->and(substr_count($mail['raw'], 'Title of '))->toBe(4)
            ->and(substr_count($mail['raw'], '?tenant='.$worlds[$name]['tenant']))->toBe(4);
        $got[] = $name.' '.$mail['to'][0];
    }
    $want = [];
    foreach ($people as $name => $ones) {
        foreach ($ones as $one) {
            $want[] = $name.' '.$one['mail'];
        }
    }
    expect($got)->toEqualCanonicalizing($want);
})->group('auth', 'tenant', 'sec', 'redis');

it('does not send an email again whose worker was killed when the server had it', function () {
    nwMail()->start(silent: true);
    $w = nwWorld('A');
    $me = nwMember($w);
    Fx::notification($w['tenant'], $me['tu'], $w['p'], ['task_id' => $w['t'], 'created_at' => Carbon::now()->subHour()]);
    $take = fn () => TenantRun::as($w['tenant'], fn () => app(Dispatcher::class)->dispatch(new TakeNotificationsForEmail($me['id'], $me['tu'])));
    $take();
    $worker = nwProcess();
    $worker->start();
    $until = microtime(true) + 30;
    while (nwMail()->taken() === [] && microtime(true) < $until) {
        usleep(50_000);
    }
    expect(nwMail()->taken())->toHaveCount(1)->and($worker->isRunning())->toBeTrue();
    // Killed outright: stop() would first ask it to finish.
    PHP_OS_FAMILY === 'Windows' ? $worker->stop(0) : $worker->signal(9);
    while ($worker->isRunning()) {
        usleep(10_000);
    }
    nwMail()->stop();
    nwMail()->start();

    // The queue gives the job out again, and somebody asks for the email again.
    expect(nwPassTime('reserved'))->toBe(1);
    $take();
    nwRun([nwProcess()]);
    expect(nwMail()->taken())->toHaveCount(1)->and(nwLeft())->toBe(0);

    // What comes later is told as usual, without the old.
    Fx::notification($w['tenant'], $me['tu'], $w['p'], ['task_id' => $w['t'], 'created_at' => Carbon::now()->subHour()]);
    $take();
    nwRun([nwProcess()]);
    expect(nwMail()->taken())->toHaveCount(2)->and(nwMail()->taken()[1]['raw'])->toContain('Subject: A new notification in Workspace A');
})->group('auth', 'redis');

it('sends it later when the mail server was away, by the rights of that later moment', function (bool $still) {
    $w = nwWorld('A');
    $me = nwMember($w);
    Fx::notification($w['tenant'], $me['tu'], $w['p'], ['task_id' => $w['t'], 'created_at' => Carbon::now()->subHour()]);
    TenantRun::as($w['tenant'], fn () => app(Dispatcher::class)->dispatch(new TakeNotificationsForEmail($me['id'], $me['tu'])));
    nwRun([nwProcess()]); // nobody listens there yet
    expect(nwLeft())->toBe(1);

    if (! $still) {
        Fx::db()->table('project_members')->where('tenant_user_id', $me['tu'])->delete();
    }
    nwMail()->start();
    nwPassTime();
    nwRun([nwProcess()]);

    expect(nwMail()->taken())->toHaveCount($still ? 1 : 0)->and(nwLeft())->toBe(0);
})->with(['still there' => [true], 'taken out of the project meanwhile' => [false]])->group('auth', 'scope', 'sec', 'redis');

it('reminds once of each due task when the command runs three times at once', function () {
    nwMail()->start();
    $w = nwWorld('A');
    $me = nwMember($w);
    $tomorrow = now('Asia/Ho_Chi_Minh')->addDay()->toDateString();
    foreach (range(1, 40) as $i) {
        Fx::task($w['tenant'], $w['p'], ['assignee_tenant_user_id' => $me['tu'], 'due_date' => $tomorrow]);
    }
    nwRun(array_map(fn (): Process => nwProcess(['notifications:remind-due-tasks', '--tenant='.$w['tenant']]), range(1, 3)));
    expect(Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->count())->toBe(40);

    nwAge($w);
    nwPassTime();
    nwRun([nwProcess(), nwProcess()]);
    expect(nwMail()->taken())->toHaveCount(1)->and(nwMail()->taken()[0]['raw'])->toContain('Subject: 40 new notifications in Workspace A')->toContain('- and 20 more');
})->group('auth', 'redis');
