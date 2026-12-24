<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Application\Sprints\ManageSprints;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-04, step 4.4: several real processes change one board at the same time (tests/Support/board-racer.php).
// TaskConcurrencyTest shows who waits for whom; here nothing is held back, and what must be true is counted afterwards.

const RACERS = 4;

/**
 * Runs the processes side by side, all let go at the same moment, and adds up what they say they did.
 *
 * @return array{written: int, same: int, conflicts: int, created: int, errors: list<string>}
 */
function boardRace(string $mode, string $tenant, string $project, int $rounds = 0): array
{
    $user = (string) User::factory()->create()->id;
    $env = ['APP_ENV' => 'testing', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null'];
    $gate = DB::connection('pgsql_admin');
    $waiting = fn (): int => (int) $gate->selectOne("select count(*) as n from pg_locks where locktype = 'advisory' and not granted and database = (select oid from pg_database where datname = current_database())")->n;

    $gate->select('select pg_advisory_lock(hashtext(?))', ['board-race']);
    try {
        $racers = [];
        foreach (range(1, RACERS) as $seed) {
            $job = json_encode(compact('mode', 'tenant', 'project', 'user', 'seed', 'rounds'), JSON_THROW_ON_ERROR);
            $racers[] = $racer = new Process([PHP_BINARY, 'tests/Support/board-racer.php', $job], base_path(), $env);
            $racer->setTimeout(90);
            $racer->start();
        }
        $until = microtime(true) + 45;
        while ($waiting() < RACERS && microtime(true) < $until) {
            usleep(20_000);
        }
        expect($waiting())->toBe(RACERS, 'processes at the gate: '.implode("\n", array_map(fn (Process $racer) => $racer->getOutput().$racer->getErrorOutput(), $racers)));
    } finally {
        $gate->select('select pg_advisory_unlock(hashtext(?))', ['board-race']);
    }

    $sum = ['written' => 0, 'same' => 0, 'conflicts' => 0, 'created' => 0, 'errors' => []];
    foreach ($racers as $racer) {
        $racer->wait();
        /** @var array{written: int, same: int, conflicts: int, created: int, errors: list<string>}|null $said */
        $said = json_decode($racer->getOutput(), true);
        expect($said)->toBeArray($racer->getOutput().$racer->getErrorOutput());
        foreach (['written', 'same', 'conflicts', 'created'] as $what) {
            $sum[$what] += $said[$what] ?? 0;
        }
        $sum['errors'] = [...$sum['errors'], ...($said['errors'] ?? [])];
    }

    return $sum;
}

it('lets exactly one of several people who drag the same card at once have it, and tells the others', function () {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE');
    $cards = array_map(fn () => Fx::task($tenant, $project), range(1, 25));

    $sum = boardRace('same', $tenant, $project);

    expect($sum)->toBe(['written' => 25, 'same' => 0, 'conflicts' => 25 * (RACERS - 1), 'created' => 0, 'errors' => []])
        ->and(Fx::db()->table('tasks')->whereIn('id', $cards)->where('status', 'DONE')->where('board_version', 2)->count())->toBe(25)
        ->and(Fx::db()->table('audit_logs')->where('action', 'task.moved')->count())->toBe(25);
})->group('auth', 'tenant');

it('loses no card, no move and no place when several people move, make, rename and plan tasks at once, nor a number of the burndown', function () {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE');
    // Next to each other in number, so that columns are numbered again all the time.
    foreach (range(1, 12) as $i) {
        Fx::task($tenant, $project, ['status' => $i % 2 === 0 ? 'TODO' : 'DONE', 'position' => $i]);
    }
    Fx::db()->table('projects')->where('id', $project)->update(['next_task_number' => 13]);
    $sprint = Fx::sprint($tenant, $project);
    Fx::db()->table('tasks')->where('project_id', $project)->where('number', '<=', 6)->update(['sprint_id' => $sprint]);
    TenantRun::as($tenant, fn () => app(ManageSprints::class)->start(Project::query()->findOrFail($project), $sprint));

    $sum = boardRace('mixed', $tenant, $project, 40);

    $rows = Fx::db()->table('tasks as t')->join('project_columns as c', 'c.id', '=', 't.column_id')->where('t.project_id', $project)->get(['t.number', 't.column_id', 't.position', 't.status', 't.board_version', 'c.status as column_status']);
    expect($sum['errors'])->toBe([])
        ->and($sum['written'])->toBeGreaterThan(40)
        ->and($sum['created'])->toBe(4 * RACERS)
        ->and($rows)->toHaveCount(12 + 4 * RACERS)
        ->and($rows->pluck('number')->sort()->values()->all())->toBe(range(1, 12 + 4 * RACERS))
        // Every move a process was told it made is there, and no other.
        ->and($rows->sum(fn (stdClass $row) => $row->board_version - 1))->toBe($sum['written'])
        ->and($rows->every(fn (stdClass $row) => $row->status === $row->column_status))->toBeTrue()
        ->and($rows->map(fn (stdClass $row) => "{$row->column_id} {$row->position}")->unique())->toHaveCount($rows->count())
        ->and(Fx::db()->table('project_columns')->where('project_id', $project)->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3, 4, 5]);

    // What the processes wrote about the sprint adds up to the tasks they left in it (P3-05).
    $events = Fx::db()->table('sprint_task_events')->where('sprint_id', $sprint);
    $left = Fx::db()->table('tasks')->where('sprint_id', $sprint);
    expect((clone $events)->count())->toBeGreaterThan(6)
        ->and((int) (clone $events)->sum('total_delta'))->toBe((clone $left)->count())
        ->and((int) (clone $events)->sum('remaining_delta'))->toBe((clone $left)->whereNotIn('status', ['DONE', 'CANCELLED'])->count());
})->group('auth', 'tenant');

it('counts every task of every sprint right when sprints start and complete while tasks go in, out and get done', function () {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE');
    $sprints = array_map(fn () => Fx::sprint($tenant, $project), range(1, 60));
    // Few tasks, so the processes keep meeting at the same one.
    foreach (array_slice($sprints, 0, 5) as $sprint) {
        Fx::task($tenant, $project, ['sprint_id' => $sprint]);
    }

    $sum = boardRace('sprints', $tenant, $project, 120);

    $entries = fn (string $action) => Fx::db()->table('audit_logs')->where('action', $action)->get();
    $states = Fx::db()->table('sprints')->where('project_id', $project)->pluck('status', 'id');
    $events = Fx::db()->table('sprint_task_events')->where('project_id', $project)->groupBy('sprint_id')->selectRaw('sprint_id, sum(total_delta) as total, sum(remaining_delta) as remaining')->get()->keyBy('sprint_id');
    expect($sum['errors'])->toBe([])
        ->and($sum['written'] + $sum['conflicts'])->toBe(120 * RACERS)
        ->and($states->filter(fn (string $status) => $status === 'ACTIVE')->count())->toBeLessThanOrEqual(1)
        ->and($states->filter(fn (string $status) => $status === 'COMPLETED')->count())->toBeGreaterThan(10)
        // Each started and completed once, whoever tried.
        ->and($entries('sprint.started')->pluck('resource_id')->sort()->values()->all())->toBe($states->reject(fn (string $status) => $status === 'PLANNED')->keys()->sort()->values()->all())
        ->and($entries('sprint.completed')->pluck('resource_id')->sort()->values()->all())->toBe($states->filter(fn (string $status) => $status === 'COMPLETED')->keys()->sort()->values()->all());

    // The burndown of a completed sprint ends at the tasks it handed on, that of the running one at the tasks it has.
    foreach ($entries('sprint.completed') as $entry) {
        expect((int) ($events[$entry->resource_id]->remaining ?? 0))->toBe(json_decode($entry->new_values)->task_count);
    }
    foreach ($states as $id => $status) {
        $tasks = Fx::db()->table('tasks')->where('sprint_id', $id);
        match ($status) {
            'PLANNED' => expect($events->has($id))->toBeFalse(),
            'ACTIVE' => expect([(int) ($events[$id]->total ?? 0), (int) ($events[$id]->remaining ?? 0)])->toBe([(clone $tasks)->count(), (clone $tasks)->whereNotIn('status', ['DONE', 'CANCELLED'])->count()]),
            default => null,
        };
    }
})->group('auth', 'tenant');
