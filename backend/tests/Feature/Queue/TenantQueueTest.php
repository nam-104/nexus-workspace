<?php

use App\Shared\Infrastructure\Queue\TenantAwareCallQueuedHandler;
use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\Jobs\FailingTenantJob;
use Tests\Support\Jobs\JobLog;
use Tests\Support\Jobs\RecordingPlatformJob;
use Tests\Support\Jobs\RecordingTenantJob;
use Tests\Support\Jobs\WriteContextToFileJob;
use Tests\Support\QueueRun;
use Tests\Support\RedisFixture;
use Tests\Support\TenantRun;

// Task P1-06.3: the tenant context through a real Redis queue and the real queue worker.

const QUEUE_TENANT_A = '0198a1c2-0000-7000-8000-00000000000a';
const QUEUE_TENANT_B = '0198a1c2-0000-7000-8000-00000000000b';

beforeEach(function () {
    JobLog::reset();
    $queue = RedisFixture::useRealQueue();
    config(['queue.connections.redis.queue' => $queue]);
    QueueRun::failedJobsInFile();
    // Fresh bindings and a quiet log, so one test never sees the failures of another.
    config(['logging.default' => 'null']);
    $GLOBALS['nexus_test_queue'] = $queue;
});

afterEach(function () {
    RedisFixture::clearQueue($GLOBALS['nexus_test_queue']);
    QueueRun::cleanUp();
});

/** Name of the Redis queue of the running test. */
function queueName(): string
{
    return (string) $GLOBALS['nexus_test_queue'];
}

/** Dispatches in the tenant context and returns once the context (and so its transaction) is closed. */
function dispatchAs(string $tenantId, RecordingTenantJob|FailingTenantJob|WriteContextToFileJob $job): void
{
    TenantRun::as($tenantId, function () use ($job) {
        dispatch($job->onConnection('redis')->onQueue(queueName()));
    });
}

it('replaces the queue handler of Laravel with the tenant-aware one', function () {
    expect(app(CallQueuedHandler::class))->toBeInstanceOf(TenantAwareCallQueuedHandler::class);
})->group('tenant', 'redis');

it('writes the tenant of the dispatching context into the payload', function () {
    dispatchAs(QUEUE_TENANT_A, new RecordingTenantJob('a'));

    $payload = QueueRun::waiting(queueName())[0];
    expect($payload['tenant_id'])->toBe(QUEUE_TENANT_A)
        ->and($payload['data']['tenant_id'])->toBe(QUEUE_TENANT_A);
})->group('tenant', 'sec', 'redis');

it('refuses to dispatch a tenant job without a tenant context, and queues nothing', function () {
    expect(function () {
        // A pending dispatch only sends when it is released, so the statement must end inside the closure.
        dispatch((new RecordingTenantJob('x'))->onConnection('redis')->onQueue(queueName()));
    })->toThrow(TenantContextNotFoundException::class);

    expect(Queue::connection('redis')->size(queueName()))->toBe(0);
})->group('tenant', 'sec', 'redis');

it('runs a platform job without any tenant, and a platform job has no tenant in its payload', function () {
    dispatch((new RecordingPlatformJob('platform'))->onConnection('redis')->onQueue(queueName()));

    $payload = QueueRun::waiting(queueName())[0];
    expect($payload)->not->toHaveKey('tenant_id');

    QueueRun::work(queueName());

    $seen = JobLog::of('platform');
    expect($seen)->toHaveCount(1)
        ->and($seen[0]['tenant'])->toBeNull()
        ->and($seen[0]['session'])->toBe('');
})->group('tenant', 'redis');

it('restores the right tenant for each job when one worker runs jobs of different tenants one after another', function () {
    dispatchAs(QUEUE_TENANT_A, new RecordingTenantJob('a1'));
    dispatchAs(QUEUE_TENANT_B, new RecordingTenantJob('b1'));
    dispatch((new RecordingPlatformJob('p1'))->onConnection('redis')->onQueue(queueName()));
    dispatchAs(QUEUE_TENANT_A, new RecordingTenantJob('a2'));

    QueueRun::work(queueName(), 4);

    foreach (['a1' => QUEUE_TENANT_A, 'b1' => QUEUE_TENANT_B, 'a2' => QUEUE_TENANT_A] as $label => $tenant) {
        $seen = JobLog::of($label);
        expect($seen)->toHaveCount(1)
            ->and($seen[0]['tenant'])->toBe($tenant)
            ->and($seen[0]['session'])->toBe($tenant)
            ->and($seen[0]['level'])->toBeGreaterThan(0);
    }

    // The platform job between two tenant jobs did not inherit the first tenant.
    expect(JobLog::of('p1')[0]['tenant'])->toBeNull()
        ->and(JobLog::of('p1')[0]['session'])->toBe('')
        ->and(app(TenantContext::class)->current())->toBeNull()
        ->and(DB::transactionLevel())->toBe(0)
        ->and(Queue::connection('redis')->size(queueName()))->toBe(0);
})->group('tenant', 'sec', 'redis');

it('ignores a tenant_id that the job itself carries', function () {
    dispatchAs(QUEUE_TENANT_A, new RecordingTenantJob('own', QUEUE_TENANT_B));

    QueueRun::work(queueName());

    expect(JobLog::of('own')[0]['tenant'])->toBe(QUEUE_TENANT_A)
        ->and(JobLog::of('own')[0]['session'])->toBe(QUEUE_TENANT_A);
})->group('tenant', 'sec', 'redis');

it('cleans the context after a job that throws, and the next job gets its own tenant', function () {
    JobLog::$failTimes = 1;
    dispatchAs(QUEUE_TENANT_A, new FailingTenantJob('boom'));
    dispatchAs(QUEUE_TENANT_B, new RecordingTenantJob('after'));

    // First run: the job throws and is released for another try. Then the other tenant's job runs.
    QueueRun::work(queueName());

    expect(app(TenantContext::class)->current())->toBeNull()
        ->and(DB::transactionLevel())->toBe(0);

    QueueRun::work(queueName(), 2);

    $after = JobLog::of('after');
    expect($after)->toHaveCount(1)
        ->and($after[0]['tenant'])->toBe(QUEUE_TENANT_B)
        ->and($after[0]['session'])->toBe(QUEUE_TENANT_B);

    // The retry of the failing job still ran as tenant A.
    $tries = JobLog::of('boom');
    expect($tries)->toHaveCount(2)
        ->and($tries[0]['tenant'])->toBe(QUEUE_TENANT_A)
        ->and($tries[1]['tenant'])->toBe(QUEUE_TENANT_A)
        ->and(app(TenantContext::class)->current())->toBeNull();
})->group('tenant', 'sec', 'redis');

it('keeps the tenant on every retry, runs failed() as the same tenant, and fails after the last try', function () {
    JobLog::$failTimes = 99;
    dispatchAs(QUEUE_TENANT_A, new FailingTenantJob('flaky'));
    dispatchAs(QUEUE_TENANT_B, new RecordingTenantJob('other'));

    QueueRun::work(queueName(), 4);

    $events = array_map(fn (array $e) => [$e['event'], $e['tenant'], $e['session']], JobLog::of('flaky'));
    expect($events)->toBe([
        ['handle', QUEUE_TENANT_A, QUEUE_TENANT_A],
        ['handle', QUEUE_TENANT_A, QUEUE_TENANT_A],
        ['handle', QUEUE_TENANT_A, QUEUE_TENANT_A],
        ['failed', QUEUE_TENANT_A, QUEUE_TENANT_A],
    ]);

    expect(QueueRun::failedJobs())->toHaveCount(1)
        ->and(JobLog::of('other')[0]['tenant'])->toBe(QUEUE_TENANT_B)
        ->and(app(TenantContext::class)->current())->toBeNull()
        ->and(DB::transactionLevel())->toBe(0);
})->group('tenant', 'sec', 'redis');

it('keeps the tenant when a failed job is retried with queue:retry', function () {
    JobLog::$failTimes = 3;
    dispatchAs(QUEUE_TENANT_A, new FailingTenantJob('again'));
    QueueRun::work(queueName(), 3);

    $failed = QueueRun::failedJobs();
    expect($failed)->toHaveCount(1);

    Artisan::call('queue:retry', ['id' => ['all']]);
    JobLog::$failTimes = 0;

    $retried = QueueRun::waiting(queueName())[0];
    expect($retried['tenant_id'])->toBe(QUEUE_TENANT_A);

    JobLog::$entries = [];
    QueueRun::work(queueName());

    $seen = JobLog::of('again');
    expect($seen)->toHaveCount(1)
        ->and($seen[0]['tenant'])->toBe(QUEUE_TENANT_A)
        ->and($seen[0]['session'])->toBe(QUEUE_TENANT_A);
})->group('tenant', 'sec', 'redis');

it('fails a tenant job at once, without running it or retrying, when its payload has no tenant', function () {
    dispatchAs(QUEUE_TENANT_A, new FailingTenantJob('orphan'));
    $payload = QueueRun::take(queueName());
    unset($payload['tenant_id'], $payload['data']['tenant_id']);
    QueueRun::pushRaw(queueName(), $payload);
    dispatchAs(QUEUE_TENANT_B, new RecordingTenantJob('next'));

    QueueRun::work(queueName(), 2);

    expect(JobLog::of('orphan'))->toBe([])
        ->and(QueueRun::failedJobs())->toHaveCount(1)
        ->and(Queue::connection('redis')->size(queueName()))->toBe(0)
        ->and(JobLog::of('next')[0]['tenant'])->toBe(QUEUE_TENANT_B)
        ->and(app(TenantContext::class)->current())->toBeNull();
})->group('tenant', 'sec', 'redis');

it('does not run a job whose payload names an invalid tenant', function (mixed $tenant) {
    dispatchAs(QUEUE_TENANT_A, new RecordingTenantJob('bad'));
    $payload = QueueRun::take(queueName());
    $payload['data']['tenant_id'] = $tenant;
    $payload['tenant_id'] = $tenant;
    QueueRun::pushRaw(queueName(), $payload);

    QueueRun::work(queueName(), 3);

    expect(JobLog::of('bad'))->toBe([])
        ->and(app(TenantContext::class)->current())->toBeNull()
        ->and(DB::transactionLevel())->toBe(0);
})->with([
    'path' => ['../other'],
    'wildcard' => ['*'],
    'number' => [42],
    'empty' => [''],
])->group('tenant', 'sec', 'redis');

it('does not let a platform job start inside someone else context', function () {
    dispatch((new RecordingPlatformJob('stray'))->onConnection('redis')->onQueue(queueName()));
    $payload = QueueRun::take(queueName());

    TenantRun::as(QUEUE_TENANT_A, function () use ($payload) {
        $job = new SyncJob(app(), json_encode($payload, JSON_THROW_ON_ERROR), 'sync', 'default');

        expect(fn () => $job->fire())->toThrow(LogicException::class);
    });

    expect(JobLog::of('stray'))->toBe([]);
})->group('tenant', 'sec', 'redis');

it('refuses to switch tenant when a job runs inline inside another tenant context (sync queue)', function () {
    dispatchAs(QUEUE_TENANT_B, new RecordingTenantJob('inline'));
    $payload = QueueRun::take(queueName());

    TenantRun::as(QUEUE_TENANT_A, function () use ($payload) {
        $job = new SyncJob(app(), json_encode($payload, JSON_THROW_ON_ERROR), 'sync', 'default');

        expect(fn () => $job->fire())->toThrow(LogicException::class, 'Cannot run as tenant');
    });

    expect(JobLog::of('inline'))->toBe([])
        ->and(app(TenantContext::class)->current())->toBeNull();
})->group('tenant', 'sec', 'redis');

it('runs a job dispatched on the sync connection inside the same tenant', function () {
    config(['queue.default' => 'sync']);

    TenantRun::as(QUEUE_TENANT_A, function () {
        RecordingTenantJob::dispatch('sync-same');
    });

    $seen = JobLog::of('sync-same');
    expect($seen)->toHaveCount(1)
        ->and($seen[0]['tenant'])->toBe(QUEUE_TENANT_A)
        ->and(app(TenantContext::class)->current())->toBeNull();
})->group('tenant', 'redis');

// The queue connection waits for the transaction of the context before it hands a job to Redis.

it('is configured to dispatch after commit', function () {
    expect(config('queue.connections.redis.after_commit'))->toBeTrue();
})->group('tenant', 'redis');

it('only hands a job to Redis after the surrounding transaction commits', function () {
    TenantRun::as(QUEUE_TENANT_A, function () {
        dispatch((new RecordingTenantJob('late'))->onConnection('redis')->onQueue(queueName()));

        expect(Queue::connection('redis')->size(queueName()))->toBe(0);

        // A nested transaction is only a savepoint: the job still waits for the outer commit.
        DB::transaction(function () {
            dispatch((new RecordingTenantJob('late-nested'))->onConnection('redis')->onQueue(queueName()));
        });

        expect(Queue::connection('redis')->size(queueName()))->toBe(0);
    });

    expect(Queue::connection('redis')->size(queueName()))->toBe(2);
})->group('tenant', 'sec', 'redis');

it('never hands a job to Redis when the transaction rolls back', function () {
    try {
        TenantRun::as(QUEUE_TENANT_A, function () {
            dispatch((new RecordingTenantJob('ghost'))->onConnection('redis')->onQueue(queueName()));

            throw new RuntimeException('the request failed after dispatching');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(Queue::connection('redis')->size(queueName()))->toBe(0)
        ->and(app(TenantContext::class)->current())->toBeNull();
})->group('tenant', 'sec', 'redis');

// A separate `php artisan queue:work` process, as in production.

it('restores the tenant inside a real queue:work process', function () {
    $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nexus-worker-'.bin2hex(random_bytes(6)).'.json';
    dispatchAs(QUEUE_TENANT_A, new WriteContextToFileJob($file));
    dispatchAs(QUEUE_TENANT_B, new WriteContextToFileJob($file.'.b'));

    $process = new Process(
        [PHP_BINARY, 'artisan', 'queue:work', 'redis', '--queue='.queueName(), '--stop-when-empty', '--tries=1', '--sleep=0'],
        base_path(),
        // Same database and Redis as this test; the queue and cache choices are made explicit.
        ['APP_ENV' => 'testing', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'DB_URL' => '', 'QUEUE_CONNECTION' => 'redis', 'CACHE_STORE' => 'array', 'REDIS_CLIENT' => 'predis', 'LOG_CHANNEL' => 'null'],
    );
    $process->setTimeout(60);
    $process->run();

    $a = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    $b = is_file($file.'.b') ? json_decode((string) file_get_contents($file.'.b'), true) : null;

    foreach ([$file, $file.'.b'] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and($a['container'] ?? null)->toBe(QUEUE_TENANT_A)
        ->and($a['session'] ?? null)->toBe(QUEUE_TENANT_A)
        ->and($b['container'] ?? null)->toBe(QUEUE_TENANT_B)
        ->and($b['session'] ?? null)->toBe(QUEUE_TENANT_B)
        // The same worker process ran both jobs one after the other.
        ->and($a['pid'] ?? null)->toBe($b['pid'] ?? 0)
        ->and($a['pid'] ?? null)->not->toBe(getmypid());
})->group('tenant', 'sec', 'redis');
