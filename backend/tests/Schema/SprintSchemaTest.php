<?php

use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Sprint;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;

// Task P3-05, step 5.1: the sprints of a project, the sprint of a task and the events of a sprint, as the database holds them.

const SPRINT_MIGRATION = '2026_12_24_000002_create_sprints_tables';

const EXCLUSION_VIOLATION = '23P01';

/** @return array{string, string} tenant and project */
function sprintProject(): array
{
    $tenant = Fx::tenant();

    return [$tenant, Fx::project($tenant, Fx::workspace($tenant))];
}

it('leaves every task of before the migration in the backlog, and rolls back without taking the extension', function () {
    [$tenant, $project] = sprintProject();
    $task = Fx::task($tenant, $project, ['sprint_id' => Fx::sprint($tenant, $project)]);
    $schema = DB::connection('pgsql_migrate')->getSchemaBuilder();

    try {
        expect(Fx::rollbackFrom(SPRINT_MIGRATION))->toBe(0)
            ->and($schema->hasTable('sprints'))->toBeFalse()
            ->and($schema->hasTable('sprint_task_events'))->toBeFalse()
            ->and($schema->hasColumn('tasks', 'sprint_id'))->toBeFalse()
            ->and(Fx::db()->table('pg_extension')->where('extname', 'btree_gist')->exists())->toBeTrue();
    } finally {
        expect(Artisan::call('migrate', ['--database' => 'pgsql_migrate', '--force' => true]))->toBe(0);
    }

    expect(Fx::db()->table('tasks')->where('id', $task)->sole()->sprint_id)->toBeNull();
})->group('db');

it('refuses days that overlap a sprint not completed of the same project, both ends included', function (string $start, string $end, ?string $state) {
    [$tenant, $project] = sprintProject();
    Fx::sprint($tenant, $project, '2027-01-10', '2027-01-20');

    expect(Fx::sqlState(fn () => Fx::sprint($tenant, $project, $start, $end)))->toBe($state);
})->with([
    'the last day' => ['2027-01-20', '2027-01-25', EXCLUSION_VIOLATION],
    'the first day' => ['2027-01-05', '2027-01-10', EXCLUSION_VIOLATION],
    'inside' => ['2027-01-12', '2027-01-13', EXCLUSION_VIOLATION],
    'around' => ['2027-01-01', '2027-01-31', EXCLUSION_VIOLATION],
    'the day after' => ['2027-01-21', '2027-01-25', null],
    'the day before' => ['2027-01-05', '2027-01-09', null],
])->group('db');

it('leaves the days of a completed sprint, and those of another project, free', function () {
    [$tenant, $project] = sprintProject();
    $other = Fx::project($tenant, Fx::workspace($tenant, 'WS-2'), 'PRJ-2');
    Fx::sprint($tenant, $project, '2027-01-10', '2027-01-20', 'COMPLETED');
    $running = Fx::sprint($tenant, $project, '2027-01-15', '2027-01-25', 'ACTIVE');

    expect(Fx::sqlState(fn () => Fx::sprint($tenant, $other, '2027-01-15', '2027-01-25', 'ACTIVE')))->toBeNull()
        ->and(Fx::sqlState(fn () => Fx::sprint($tenant, $project, '2027-01-25', '2027-01-30')))->toBe(EXCLUSION_VIOLATION);

    Fx::db()->table('sprints')->where('id', $running)->update(['status' => 'COMPLETED', 'completed_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::sprint($tenant, $project, '2027-01-25', '2027-01-30')))->toBeNull();
})->group('db');

it('lets a project have one active sprint', function () {
    [$tenant, $project] = sprintProject();
    Fx::sprint($tenant, $project, '2027-01-01', '2027-01-10', 'ACTIVE');
    $next = Fx::sprint($tenant, $project, '2027-01-11', '2027-01-20');

    expect(Fx::sqlState(fn () => Fx::db()->table('sprints')->where('id', $next)->update(['status' => 'ACTIVE', 'started_at' => now()])))->toBe('23505');
})->group('db');

it('refuses an unknown status, days the wrong way round, and times that do not go with the status', function () {
    [$tenant, $project] = sprintProject();
    $sprint = Fx::db()->table('sprints')->where('id', Fx::sprint($tenant, $project, '2027-01-10', '2027-01-20'));
    $write = fn (array $values) => Fx::sqlState(fn () => (clone $sprint)->update($values));

    expect($write(['end_date' => '2027-01-09']))->toBe('23514')
        ->and($write(['end_date' => '2027-01-10']))->toBeNull()
        ->and($write(['status' => 'PAUSED', 'started_at' => now()]))->toBe('23514')
        ->and($write(['status' => 'ACTIVE']))->toBe('23514')
        ->and($write(['started_at' => now()]))->toBe('23514')
        ->and($write(['status' => 'COMPLETED', 'started_at' => now()]))->toBe('23514')
        ->and($write(['status' => 'ACTIVE', 'started_at' => now(), 'completed_at' => now()]))->toBe('23514')
        ->and($write(['status' => 'COMPLETED', 'completed_at' => now()]))->toBe('23514')
        ->and($write(['status' => 'ACTIVE', 'started_at' => now()]))->toBeNull()
        ->and($write(['status' => 'COMPLETED', 'completed_at' => now()]))->toBeNull();
})->group('db');

it('holds a task to a sprint of its own project', function () {
    [$tenant, $project] = sprintProject();
    $other = Fx::project($tenant, Fx::workspace($tenant, 'WS-2'), 'PRJ-2');

    expect(Fx::sqlState(fn () => Fx::task($tenant, $project, ['sprint_id' => Fx::sprint($tenant, $other)])))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::task($tenant, $project, ['sprint_id' => Fx::sprint($tenant, $project)])))->toBeNull();
})->group('db');

it('puts the tasks of a sprint that goes in the backlog, the deleted ones too, and changes nothing else of them', function () {
    [$tenant, $project] = sprintProject();
    $sprint = Fx::sprint($tenant, $project);
    $tasks = [Fx::task($tenant, $project, ['sprint_id' => $sprint]), Fx::task($tenant, $project, ['sprint_id' => $sprint, 'deleted_at' => now()])];
    $rows = fn () => Fx::db()->table('tasks')->whereIn('id', $tasks)->orderBy('number')->get()->map(fn ($row) => (array) $row)->all();
    $before = $rows();

    expect(Fx::sqlState(fn () => Fx::db()->table('sprints')->where('id', $sprint)->delete()))->toBeNull()
        ->and($rows())->toBe(array_map(fn (array $row) => [...$row, 'sprint_id' => null], $before));
})->group('db');

it('takes only the changes an event can stand for', function () {
    [$tenant, $project] = sprintProject();
    [$sprint, $task] = [Fx::sprint($tenant, $project), Fx::task($tenant, $project)];
    $allowed = [[1, 1], [1, 0], [-1, -1], [-1, 0], [0, 1], [0, -1]];

    foreach (range(-2, 2) as $total) {
        foreach (range(-2, 2) as $remaining) {
            expect(Fx::sqlState(fn () => Fx::sprintTaskEvent($tenant, $project, $sprint, $task, $total, $remaining)))
                ->toBe(in_array([$total, $remaining], $allowed, true) ? null : '23514', "{$total}, {$remaining}");
        }
    }
})->group('db');

it('holds an event to a sprint and a task of its own project', function () {
    [$tenant, $project] = sprintProject();
    $other = Fx::project($tenant, Fx::workspace($tenant, 'WS-2'), 'PRJ-2');
    [$sprint, $task] = [Fx::sprint($tenant, $project), Fx::task($tenant, $project)];

    expect(Fx::sqlState(fn () => Fx::sprintTaskEvent($tenant, $project, Fx::sprint($tenant, $other), $task)))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::sprintTaskEvent($tenant, $project, $sprint, Fx::task($tenant, $other))))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::sprintTaskEvent($tenant, $project, $sprint, $task)))->toBeNull();
})->group('db');

it('lets the application add events and never change or remove them', function (string $connection) {
    [$tenant, $project] = sprintProject();
    [$sprint, $task] = [Fx::sprint($tenant, $project), Fx::task($tenant, $project)];
    $as = fn (Closure $statement) => Fx::sqlState(fn () => Fx::asTenant($tenant, function (ConnectionInterface $db) use ($statement): void {
        $statement($db);
    }, $connection));

    expect($as(fn (ConnectionInterface $db) => $db->table('sprint_task_events')->insert(['tenant_id' => $tenant, 'project_id' => $project, 'sprint_id' => $sprint, 'task_id' => $task, 'total_delta' => 1, 'remaining_delta' => 1])))->toBeNull()
        ->and($as(fn (ConnectionInterface $db) => $db->table('sprint_task_events')->update(['remaining_delta' => 0])))->toBe('42501')
        ->and($as(fn (ConnectionInterface $db) => $db->table('sprint_task_events')->delete()))->toBe('42501')
        ->and($as(fn (ConnectionInterface $db) => $db->statement('truncate sprint_task_events')))->toBe('42501')
        ->and(Fx::db()->table('sprint_task_events')->sole()->remaining_delta)->toBe(1);
})->with(['application' => 'pgsql', 'super-admin' => 'pgsql_admin'])->group('db', 'rls', 'sec');

it('keeps a sprint and a task that have events, until their project or tenant goes', function (string $table) {
    [$tenant, $project] = sprintProject();
    $sprint = Fx::sprint($tenant, $project);
    $task = Fx::task($tenant, $project, ['sprint_id' => $sprint]);
    Fx::sprintTaskEvent($tenant, $project, $sprint, $task);

    expect(Fx::sqlState(fn () => Fx::db()->table('sprints')->where('id', $sprint)->delete()))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::db()->table('tasks')->where('id', $task)->delete()))->toBe('23503')
        ->and(Fx::sqlState(fn () => Fx::db()->table($table)->where('id', $table === 'projects' ? $project : $tenant)->delete()))->toBeNull();
    foreach (['sprints', 'tasks', 'sprint_task_events'] as $gone) {
        expect(Fx::db()->table($gone)->count())->toBe(0, $gone);
    }
})->with(['projects', 'tenants'])->group('db');

it('builds sprints in every status in one project without violating any constraint', function () {
    $tenant = Tenant::factory()->create();

    app(TenantContext::class)->run($tenant->id, function () {
        $project = Project::factory()->create();
        $active = Sprint::factory()->active()->create(['project_id' => $project->id]);
        Sprint::factory()->completed()->create(['project_id' => $project->id]);
        $planned = Sprint::factory()->count(5)->create(['project_id' => $project->id]);
        // Without a project given, one is made in the same tenant.
        Sprint::factory()->create();

        expect($active->refresh()->status)->toBe(Sprint::ACTIVE)
            ->and($planned[0]->refresh()->status)->toBe(Sprint::PLANNED)
            ->and($planned[0]->start_date->diffInDays($planned[0]->end_date))->toBe(13.0);
    });

    expect(Fx::db()->table('sprints')->where('tenant_id', $tenant->id)->count())->toBe(8);
})->group('db');
