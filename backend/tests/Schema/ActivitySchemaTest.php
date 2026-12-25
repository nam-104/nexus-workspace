<?php

use App\Modules\Work\Infrastructure\Persistence\Models\Activity;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-07, step 7.1: the activities of projects and tasks, as the database holds them.

/** @return array{0: string, 1: string} a tenant and a project of it */
function activityProject(): array
{
    $tenant = Fx::tenant();

    return [$tenant, Fx::project($tenant, Fx::workspace($tenant))];
}

/** The number of activities there are. */
function activityCount(): int
{
    return Fx::db()->table('activities')->count();
}

it('comes and goes with its migration', function () {
    $schema = DB::connection('pgsql_migrate')->getSchemaBuilder();

    try {
        expect(Fx::rollbackFrom('2026_12_25_000001_create_activities_table'))->toBe(0)->and($schema->hasTable('activities'))->toBeFalse();
    } finally {
        expect(Artisan::call('migrate', ['--database' => 'pgsql_migrate', '--force' => true]))->toBe(0);
    }
    expect($schema->hasTable('activities'))->toBeTrue();
})->group('db');

it('lets the application add activities and never change or remove them', function (string $connection) {
    [$tenant, $project] = activityProject();
    $as = fn (Closure $statement) => Fx::sqlState(fn () => Fx::asTenant($tenant, function (ConnectionInterface $db) use ($statement): void {
        $statement($db);
    }, $connection));

    expect($as(fn (ConnectionInterface $db) => $db->table('activities')->insert(['tenant_id' => $tenant, 'project_id' => $project, 'action' => 'project.created', 'subject_type' => 'project', 'subject_id' => $project])))->toBeNull()
        ->and($as(fn (ConnectionInterface $db) => $db->table('activities')->update(['action' => 'x'])))->toBe('42501')
        ->and($as(fn (ConnectionInterface $db) => $db->table('activities')->delete()))->toBe('42501')
        ->and($as(fn (ConnectionInterface $db) => $db->statement('truncate activities')))->toBe('42501')
        ->and(Fx::db()->table('activities')->sole()->action)->toBe('project.created');
})->with(['application' => 'pgsql', 'super-admin' => 'pgsql_admin'])->group('db', 'rls', 'sec');

it('holds an activity to a task of its own project, also when it is one of many', function () {
    [$tenant, $project] = activityProject();
    $other = Fx::project($tenant, Fx::workspace($tenant, 'OTHER'), 'OTHER');
    $batch = Fx::activity($tenant, $project);

    foreach ([[], ['batch_id' => $batch]] as $columns) {
        expect(Fx::sqlState(fn () => Fx::activity($tenant, $project, [...$columns, 'task_id' => Fx::task($tenant, $other)])))->toBe('23503')
            ->and(Fx::sqlState(fn () => Fx::activity($tenant, $project, [...$columns, 'task_id' => Fx::task($tenant, $project)])))->toBeNull();
    }
})->group('db', 'tenant');

it('takes a part of an activity on many tasks only for one task, in its own project, and not as a part of itself', function () {
    [$tenant, $project] = activityProject();
    $elsewhere = Fx::activity($tenant, Fx::project($tenant, Fx::workspace($tenant, 'OTHER'), 'OTHER'));
    $task = Fx::task($tenant, $project);
    $batch = Fx::activity($tenant, $project);
    $id = (string) Str::uuid();

    expect(Fx::sqlState(fn () => Fx::activity($tenant, $project, ['batch_id' => $batch])))->toBe('23514')
        ->and(Fx::sqlState(fn () => Fx::activity($tenant, $project, ['id' => $id, 'task_id' => $task, 'batch_id' => $id])))->toBe('23514')
        ->and(Fx::sqlState(fn () => Fx::activity($tenant, $project, ['task_id' => $task, 'batch_id' => $elsewhere])))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::activity($tenant, $project, ['task_id' => $task, 'batch_id' => (string) Str::uuid()])))->toBe('23503');
})->group('db');

it('knows the kinds of subject the code knows, and no other', function () {
    [$tenant, $project] = activityProject();

    foreach (Activity::SUBJECTS as $subject) {
        expect(Fx::sqlState(fn () => Fx::activity($tenant, $project, ['subject_type' => $subject])))->toBeNull($subject);
    }
    expect(Fx::sqlState(fn () => Fx::activity($tenant, $project, ['subject_type' => 'employee'])))->toBe('23514');
})->group('db');

it('takes the time of writing, not that of the start of the transaction', function () {
    [$tenant, $project] = activityProject();
    $insert = fn (ConnectionInterface $db) => $db->table('activities')->insert(['tenant_id' => $tenant, 'project_id' => $project, 'action' => 'x', 'subject_type' => 'project', 'subject_id' => $project]);

    $started = Fx::asTenant($tenant, function (ConnectionInterface $db) use ($insert): string {
        $insert($db);
        $db->select('select pg_sleep(0.02)');
        $insert($db);

        return $db->selectOne('select now()::text as t')->t;
    });

    $times = Fx::db()->table('activities')->orderBy('occurred_at')->selectRaw('extract(epoch from occurred_at - ?::timestamptz) * 1000 as ms', [$started])->pluck('ms');
    expect((float) $times[0])->toBeGreaterThan(0.0)
        ->and((float) $times[1] - (float) $times[0])->toBeGreaterThanOrEqual(20.0);
})->group('db');

it('goes with its task, project or tenant, and with nothing else', function () {
    [$tenant, $project] = activityProject();
    $user = Fx::user();
    $task = Fx::task($tenant, $project);
    $batch = Fx::activity($tenant, $project, ['actor_id' => $user]);
    $part = Fx::activity($tenant, $project, ['task_id' => $task, 'batch_id' => $batch, 'actor_id' => $user]);

    // The account goes: who did it stays as it was written, as in audit_logs.
    Fx::db()->table('users')->where('id', $user)->delete();
    expect(Fx::db()->table('activities')->where('id', $part)->sole()->actor_id)->toBe($user);

    // The task goes with its part; what was done in the project stays.
    Fx::db()->table('tasks')->where('id', $task)->delete();
    expect(Fx::db()->table('activities')->pluck('id')->all())->toBe([$batch]);

    foreach (['projects' => $project, 'tenants' => $tenant] as $table => $id) {
        if ($table === 'tenants') {
            [$tenant, $project] = activityProject();
            $id = $tenant;
        }
        Fx::activity($tenant, $project, ['task_id' => Fx::task($tenant, $project), 'batch_id' => Fx::activity($tenant, $project)]);
        Fx::db()->table($table)->where('id', $id)->delete();
        expect(activityCount())->toBe(0, $table);
    }
})->group('db');

it('reads back what was written, in the current tenant only', function () {
    [$tenant, $project] = activityProject();
    [$other, $theirs] = activityProject();
    Fx::activity($other, $theirs);

    TenantRun::as($tenant, function () use ($tenant, $project): void {
        // The tenant, who and when are not taken from input.
        $made = Activity::query()->create([
            'project_id' => $project, 'action' => 'project.updated', 'subject_type' => 'project', 'subject_id' => $project,
            'old_values' => ['name' => 'Cũ'], 'new_values' => ['name' => 'Mới'],
            'tenant_id' => (string) Str::uuid(), 'actor_id' => (string) Str::uuid(), 'occurred_at' => '2020-01-01',
        ]);
        $read = Activity::query()->sole();

        expect([$read->id, $read->tenant_id, $read->actor_id, $read->task_id, $read->batch_id])->toBe([$made->id, $tenant, null, null, null])
            ->and([$read->old_values, $read->new_values])->toBe([['name' => 'Cũ'], ['name' => 'Mới']])
            ->and($read->occurred_at->year)->toBeGreaterThan(2025);
    });
})->group('db', 'tenant');

it('finds the newest activities of a project and of a task by an index, without sorting', function () {
    [$tenant, $project] = activityProject();
    $task = Fx::task($tenant, $project);
    $batch = Fx::activity($tenant, $project);
    // Most rows belong to elsewhere: the plan of a table that is all one project says nothing.
    [$far, $theirs] = activityProject();
    foreach ([[$tenant, $project, null, null, 1000], [$tenant, $project, $task, $batch, 1000], [$far, $theirs, null, null, 8000]] as [$t, $p, $on, $part, $rows]) {
        Fx::db()->insert("insert into activities (tenant_id, project_id, task_id, batch_id, action, subject_type, subject_id, occurred_at)
            select ?, ?, ?::uuid, ?::uuid, 'x', 'project', ?, now() - n * interval '1 second' from generate_series(1, ?::int) n", [$t, $p, $on, $part, $p, $rows]);
    }
    DB::connection('pgsql_migrate')->statement('analyze activities');

    $plan = fn (string $where, array $bindings) => implode("\n", array_map(fn (object $row): string => implode(' ', (array) $row), Fx::asTenant($tenant, fn (ConnectionInterface $db) => $db->select(
        "explain select * from activities where tenant_id = ? and project_id = ? and {$where} and (occurred_at, id) < (now(), '0198a1c2-0000-7000-8000-0000000000fe') order by occurred_at desc, id desc limit 21", [$tenant, $project, ...$bindings]))));

    foreach (['idx_activities_project' => ['batch_id is null', []], 'idx_activities_task' => ['task_id = ?', [$task]]] as $index => [$where, $bindings]) {
        $found = $plan($where, $bindings);
        // The cursor is a bound of the index, not a filter over what it reads.
        expect($found)->toContain($index)->and(str_contains($found, 'Sort'))->toBeFalse($found)
            ->and(preg_match('/Index Cond: .*ROW\(occurred_at, id\) </', $found))->toBe(1, $found);
    }
})->group('db', 'perf');
