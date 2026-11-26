<?php

use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\MigratesSchema;
use Tests\Support\Jobs\FailingTenantJob;
use Tests\Support\Jobs\JobLog;
use Tests\Support\QueueRun;
use Tests\Support\RedisFixture;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-16 (step 16.4): the failed_jobs table. A job of any workspace (or of none) that fails for good leaves its whole
// payload there, so the application role may only add a row; an operator reads and retries as the super-admin role.

// The table comes from a migration, so the schema is built here: a database that nobody migrated has no failed_jobs.
uses(MigratesSchema::class);

const FAILED_JOBS_TENANT = '0198a1c2-0000-7000-8000-0000000000fa';

beforeEach(function () {
    JobLog::reset();
    $queue = RedisFixture::useRealQueue();
    config(['queue.connections.redis.queue' => $queue, 'logging.default' => 'null']);
    $GLOBALS['nexus_test_failed_queue'] = $queue;
    Fx::db()->table('failed_jobs')->delete();
});

afterEach(function () {
    RedisFixture::clearQueue($GLOBALS['nexus_test_failed_queue']);
    Fx::db()->table('failed_jobs')->delete();
});

/** A job of the workspace that fails on every try, run by the real worker until it gives up. */
function failForGood(string $label): void
{
    JobLog::$failTimes = 99;
    TenantRun::as(FAILED_JOBS_TENANT, function () use ($label) {
        dispatch((new FailingTenantJob($label))->onConnection('redis')->onQueue((string) $GLOBALS['nexus_test_failed_queue']));
    });
    QueueRun::work((string) $GLOBALS['nexus_test_failed_queue'], 4);
}

it('stores a job that failed for good, with its workspace in the payload and the reason', function () {
    QueueRun::failedJobsInDatabase();

    failForGood('lost');

    expect(Fx::db()->table('failed_jobs')->count())->toBe(1);
    $row = Fx::db()->table('failed_jobs')->sole();
    expect($row->queue)->toBe($GLOBALS['nexus_test_failed_queue'])
        ->and($row->connection)->toBe('redis')
        ->and($row->exception)->toContain('the job failed on purpose')
        ->and(json_decode($row->payload, true)['tenant_id'])->toBe(FAILED_JOBS_TENANT)
        ->and($row->uuid)->not->toBe('')
        ->and($row->failed_at)->not->toBeNull();
})->group('db', 'tenant', 'redis');

it('lets the application role add a failed job but not read, change, delete or empty them', function () {
    QueueRun::failedJobsInDatabase();
    failForGood('lost');
    $uuid = (string) Fx::db()->table('failed_jobs')->value('uuid');

    $denied = fn (Closure $statement) => Fx::sqlState($statement);

    // 42501 = insufficient_privilege
    expect($denied(fn () => DB::table('failed_jobs')->count()))->toBe('42501')
        // no WHERE: a condition on a column would need the privilege to read it, and hide a missing UPDATE privilege
        ->and($denied(fn () => DB::table('failed_jobs')->update(['queue' => 'x'])))->toBe('42501')
        ->and($denied(fn () => DB::table('failed_jobs')->delete()))->toBe('42501')
        ->and($denied(fn () => DB::statement('TRUNCATE failed_jobs')))->toBe('42501')
        ->and(Fx::db()->table('failed_jobs')->where('uuid', $uuid)->value('queue'))->not->toBe('x');
})->group('db', 'sec', 'redis');

it('is read and retried by an operator on the super-admin connection, and the job keeps its workspace', function () {
    QueueRun::failedJobsInDatabase();
    failForGood('again');
    $queue = (string) $GLOBALS['nexus_test_failed_queue'];

    // What QUEUE_FAILED_CONNECTION=pgsql_admin does for php artisan queue:failed and queue:retry.
    config(['queue.failed.database' => 'pgsql_admin']);
    app()->forgetInstance('queue.failer');

    expect(QueueRun::failedJobs())->toHaveCount(1);
    expect(Artisan::call('queue:retry', ['id' => ['all']]))->toBe(0);

    expect(Fx::db()->table('failed_jobs')->count())->toBe(0)
        ->and(QueueRun::waiting($queue)[0]['tenant_id'])->toBe(FAILED_JOBS_TENANT);
})->group('db', 'sec', 'redis');

it('takes the failed jobs of every workspace into one table that no request reads', function () {
    QueueRun::failedJobsInDatabase();
    failForGood('first');
    JobLog::reset();
    // A job of another workspace, run through the same worker
    JobLog::$failTimes = 99;
    TenantRun::as('0198a1c2-0000-7000-8000-0000000000fb', function () {
        dispatch((new FailingTenantJob('second'))->onConnection('redis')->onQueue((string) $GLOBALS['nexus_test_failed_queue']));
    });
    QueueRun::work((string) $GLOBALS['nexus_test_failed_queue'], 4);

    $tenants = Fx::db()->table('failed_jobs')->pluck('payload')->map(fn (string $payload) => json_decode($payload, true)['tenant_id'])->sort()->values()->all();

    expect($tenants)->toBe([FAILED_JOBS_TENANT, '0198a1c2-0000-7000-8000-0000000000fb']);
    // No row-level security on it: the privilege is the only guard, so the table holds no tenant column to filter on.
    expect(Fx::db()->selectOne("SELECT relrowsecurity FROM pg_class WHERE relname = 'failed_jobs'")->relrowsecurity)->toBeFalse();
})->group('db', 'sec', 'redis');
