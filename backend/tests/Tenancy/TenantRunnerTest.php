<?php

use App\Shared\MultiTenancy\TenantContext;
use App\Shared\MultiTenancy\TenantRunner;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Assert;
use Tests\Support\Commands\TouchTenantsCommand;
use Tests\Support\Jobs\JobLog;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-06.4: work that visits every tenant (scheduled tasks, console commands), on the migrated schema.

beforeEach(function () {
    JobLog::reset();
    TouchTenantsCommand::$failFor = [];
    config(['logging.default' => 'null']);
    Log::forgetChannel();
    Artisan::registerCommand(new TouchTenantsCommand);
});

/**
 * Creates $count active tenants and returns their ids in the order the lister yields them (by id).
 *
 * @return list<string>
 */
function activeTenants(int $count): array
{
    $ids = [];

    for ($i = 0; $i < $count; $i++) {
        $ids[] = Fx::tenant();
    }

    sort($ids);

    return $ids;
}

/** Number of departments the test command wrote for the tenant. */
function touched(string $tenantId): int
{
    return Fx::db()->table('departments')->where('tenant_id', $tenantId)->count();
}

/** Tenant id the database session believes in right now (empty when none). */
function sessionOfRunner(): string
{
    $value = DB::selectOne("select coalesce(current_setting('app.current_tenant_id', true), '') as tenant")?->tenant;

    return is_string($value) ? $value : '';
}

/** Whether the process is back to having no tenant anywhere. */
function isClean(): bool
{
    return app(TenantContext::class)->current() === null && sessionOfRunner() === '' && DB::transactionLevel() === 0;
}

it('visits each active tenant once, each in its own context, and skips the others', function () {
    $active = activeTenants(3);
    Fx::tenant('SUSPENDED');
    Fx::tenant('PENDING');
    Fx::tenant('EXPIRED');

    expect(Artisan::call('test:touch-tenants'))->toBe(0);

    $visits = JobLog::$entries;
    expect(array_column($visits, 'label'))->toBe($active);

    foreach ($visits as $visit) {
        expect($visit['tenant'])->toBe($visit['label'])
            ->and($visit['session'])->toBe($visit['label'])
            ->and($visit['level'])->toBeGreaterThan(0);
    }

    foreach ($active as $id) {
        expect(touched($id))->toBe(1);
    }

    expect(Fx::db()->table('departments')->count())->toBe(3)
        ->and(isClean())->toBeTrue()
        ->and(Artisan::output())->toContain('3 succeeded, 0 failed, 0 skipped');
})->group('tenant', 'sec');

it('keeps going after a tenant fails, rolls its work back and exits with a failure code', function () {
    [$first, $second, $third] = activeTenants(3);
    TouchTenantsCommand::$failFor = [$second];

    expect(Artisan::call('test:touch-tenants'))->toBe(1);

    $visits = JobLog::$entries;
    expect(array_column($visits, 'label'))->toBe([$first, $second, $third]);

    // The tenant after the failing one started clean, in its own context.
    expect($visits[2]['tenant'])->toBe($third)
        ->and($visits[2]['session'])->toBe($third)
        ->and(touched($first))->toBe(1)
        ->and(touched($second))->toBe(0)
        ->and(touched($third))->toBe(1)
        ->and(isClean())->toBeTrue();

    $output = Artisan::output();
    expect($output)->toContain('2 succeeded, 1 failed, 0 skipped')
        ->and($output)->toContain($second)
        ->and($output)->toContain('this tenant failed on purpose');
})->group('tenant', 'sec');

it('stops at the first failure with --fail-fast and lists the tenants it did not reach', function () {
    [$first, $second, $third] = activeTenants(3);
    TouchTenantsCommand::$failFor = [$first];

    expect(Artisan::call('test:touch-tenants', ['--fail-fast' => true]))->toBe(1);

    expect(array_column(JobLog::$entries, 'label'))->toBe([$first])
        ->and(touched($first))->toBe(0)
        ->and(touched($second))->toBe(0)
        ->and(touched($third))->toBe(0)
        ->and(isClean())->toBeTrue();

    // The output can be read once, so keep it.
    $output = Artisan::output();
    expect($output)->toContain('0 succeeded, 1 failed, 2 skipped')
        ->and($output)->toContain('stopped at the first failure');
})->group('tenant');

it('refuses to start inside a tenant context and runs nothing', function () {
    $ids = activeTenants(2);

    $code = TenantRun::as($ids[0], fn () => Artisan::call('test:touch-tenants'));

    expect($code)->toBe(1)
        ->and(JobLog::$entries)->toBe([])
        ->and(Artisan::output())->toContain('cannot start inside the context of tenant')
        ->and(isClean())->toBeTrue();
})->group('tenant', 'sec');

it('runs only the tenants named with --tenant', function () {
    [$first, $second, $third] = activeTenants(3);

    expect(Artisan::call('test:touch-tenants', ['--tenant' => [$third, strtoupper($first), $third]]))->toBe(0);

    // In the order given, each tenant once (the repeated id and the upper-case spelling collapse).
    expect(array_column(JobLog::$entries, 'label'))->toBe([$third, $first])
        ->and(touched($second))->toBe(0)
        ->and(isClean())->toBeTrue();
})->group('tenant');

it('reports a named tenant that is not active as a failure but still runs the others', function () {
    [$active] = activeTenants(1);
    $suspended = Fx::tenant('SUSPENDED');
    $unknown = '0198a1c2-0000-7000-8000-0000000000ff';

    expect(Artisan::call('test:touch-tenants', ['--tenant' => [$suspended, $active, $unknown]]))->toBe(1);

    expect(array_column(JobLog::$entries, 'label'))->toBe([$active])
        ->and(touched($suspended))->toBe(0);

    $output = Artisan::output();
    expect($output)->toContain('2 failed')
        ->and($output)->toContain($suspended)
        ->and($output)->toContain($unknown);
})->group('tenant', 'sec');

it('refuses a malformed --tenant before running anything', function (string $bad) {
    activeTenants(2);

    expect(Artisan::call('test:touch-tenants', ['--tenant' => [$bad]]))->toBe(1)
        ->and(JobLog::$entries)->toBe([])
        ->and(Artisan::output())->toContain('UUID');
})->with([
    'word' => ['acme'],
    'injection' => ["' OR 1=1 --"],
    'path' => ['../x'],
])->group('tenant', 'sec');

it('skips a tenant that stopped being active after the list was read', function () {
    [$first, $second] = activeTenants(2);

    $result = app(TenantRunner::class)->runForEach(function (string $tenantId) use ($first, $second) {
        if ($tenantId === $first) {
            Fx::db()->table('tenants')->where('id', $second)->update(['status' => 'SUSPENDED']);
        }
    });

    expect($result->succeeded)->toBe([$first])
        ->and($result->skipped)->toBe([$second])
        ->and($result->hasFailures())->toBeFalse()
        ->and(isClean())->toBeTrue();
})->group('tenant', 'sec');

it('returns what happened for each tenant and keeps the exception of a failure', function () {
    [$first, $second] = activeTenants(2);

    $result = app(TenantRunner::class)->runForEach(function (string $tenantId) use ($second) {
        if ($tenantId === $second) {
            throw new DomainException('broken tenant');
        }
    });

    expect($result->succeeded)->toBe([$first])
        ->and(array_keys($result->failed))->toBe([$second])
        ->and($result->failed[$second])->toBeInstanceOf(DomainException::class)
        ->and($result->skipped)->toBe([])
        ->and($result->stoppedEarly)->toBeFalse()
        ->and($result->hasFailures())->toBeTrue();
})->group('tenant');

it('puts the tenant in every log line while it runs, and removes it afterwards', function () {
    [$first, $second] = activeTenants(2);
    TouchTenantsCommand::$failFor = [$second];
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = ['message' => $event->message, 'context' => $event->context];
    });
    // Something that was already in the shared context (a request id, for example) must survive.
    Log::shareContext(['request_id' => 'run-0001']);

    Artisan::call('test:touch-tenants');

    $visiting = array_values(array_filter($logged, fn (array $line) => $line['message'] === 'visiting tenant'));
    expect($visiting)->toHaveCount(2)
        ->and($visiting[0]['context']['tenant_id'] ?? null)->toBe($first)
        ->and($visiting[1]['context']['tenant_id'] ?? null)->toBe($second);

    // The failure is reported inside the failing tenant's context, so the report names it.
    $failure = array_values(array_filter($logged, fn (array $line) => ($line['context']['exception'] ?? null) instanceof RuntimeException));
    expect($failure)->toHaveCount(1)
        ->and($failure[0]['context']['tenant_id'] ?? null)->toBe($second);

    $seen = count($logged);
    Log::info('after the run');
    $after = array_slice($logged, $seen)[0]['context'] ?? [];
    expect($after)->not->toHaveKey('tenant_id')
        ->and($after['request_id'] ?? null)->toBe('run-0001');

    // A log channel created after the run starts from the shared context: it has the request id and no tenant.
    Log::forgetChannel();
    $seen = count($logged);
    Log::info('fresh channel');
    $fresh = array_slice($logged, $seen)[0]['context'] ?? [];
    expect($fresh)->not->toHaveKey('tenant_id')
        ->and($fresh['request_id'] ?? null)->toBe('run-0001');
})->group('tenant', 'sec');

it('visits a large number of tenants once each without holding them all in memory', function () {
    $ids = activeTenants(120);
    $seen = [];

    $result = app(TenantRunner::class)->runForEach(function (string $tenantId) use (&$seen) {
        $seen[] = $tenantId;
    });

    expect($seen)->toBe($ids)
        ->and($result->succeeded)->toBe($ids)
        ->and(isClean())->toBeTrue();
})->group('tenant');

it('keeps tenants apart when run through PgBouncer', function () {
    config(['database.connections.pooled_app' => config('database.connections.pgsql_pooled'), 'database.default' => 'pooled_app']);
    DB::purge('pooled_app');

    try {
        DB::connection('pooled_app')->selectOne('select 1');
    } catch (QueryException $e) {
        if (getenv('NEXUS_REQUIRE_POOL')) {
            throw $e;
        }

        Assert::markTestSkipped('PgBouncer is not reachable: '.$e->getMessage());
    }

    $ids = activeTenants(6);
    TouchTenantsCommand::$failFor = [$ids[2]];

    expect(Artisan::call('test:touch-tenants'))->toBe(1);

    foreach (JobLog::$entries as $visit) {
        expect($visit['tenant'])->toBe($visit['label'])
            ->and($visit['session'])->toBe($visit['label']);
    }

    expect(array_column(JobLog::$entries, 'label'))->toBe($ids)
        ->and(touched($ids[2]))->toBe(0)
        ->and(touched($ids[3]))->toBe(1)
        ->and(isClean())->toBeTrue();
})->group('tenant', 'sec');
