<?php

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;

// Task P3-04, step 4.1: the columns of a project's board and the place of a task on it, as the database holds them, and
// what the migration makes of the projects and tasks of before it.

const BOARD_MIGRATION = '2026_12_24_000001_create_project_columns_table';

/** @return array{string, string} tenant and project */
function boardProject(): array
{
    $tenant = Fx::tenant();

    return [$tenant, Fx::project($tenant, Fx::workspace($tenant))];
}

it('gives every project and task of before the migration its board, tenant by tenant', function () {
    [$a, $b, $empty] = [Fx::tenant(), Fx::tenant(), Fx::tenant()];
    $ws = Fx::workspace($a);
    $live = Fx::project($a, $ws, 'LIVE', 'ACTIVE');
    $projects = [
        $live,
        Fx::project($a, $ws, 'ARCH', 'ARCHIVED', 'ACTIVE'),
        Fx::project($a, $ws, 'GONE'),
        Fx::project($a, $ws, 'BARE'),
        Fx::project($b, Fx::workspace($b), 'LIVE'),
    ];
    Fx::db()->table('projects')->where('id', $projects[2])->update(['deleted_at' => now()]);

    // Written out of order, so the order of the board can only come from the number.
    $third = Fx::task($a, $live, ['number' => 3]);
    $first = Fx::task($a, $live, ['number' => 1]);
    $deleted = Fx::task($a, $live, ['number' => 2, 'deleted_at' => now()]);
    $done = Fx::task($a, $live, ['number' => 4, 'status' => 'DONE']);
    $others = [Fx::task($a, $projects[1], ['status' => 'IN_REVIEW']), Fx::task($a, $projects[2], ['status' => 'CANCELLED']), Fx::task($b, $projects[4], ['status' => 'IN_PROGRESS'])];
    Fx::db()->table('tasks')->update(['updated_at' => '2026-01-01 00:00:00+00']);

    try {
        expect(Fx::rollbackFrom(BOARD_MIGRATION))->toBe(0)
            ->and(DB::connection('pgsql_migrate')->getSchemaBuilder()->hasTable('project_columns'))->toBeFalse()
            ->and(DB::connection('pgsql_migrate')->getSchemaBuilder()->hasColumn('tasks', 'column_id'))->toBeFalse()
            ->and(Fx::db()->table('tasks')->count())->toBe(7);
    } finally {
        expect(Artisan::call('migrate', ['--database' => 'pgsql_migrate', '--force' => true]))->toBe(0);
    }

    foreach ($projects as $project) {
        expect(Fx::db()->table('project_columns')->where('project_id', $project)->orderBy('position')->pluck('name', 'status')->all())->toBe(ProjectColumn::DEFAULTS);
    }
    expect(Fx::db()->table('project_columns')->count())->toBe(25)
        ->and(Fx::db()->table('project_columns')->where('tenant_id', $b)->count())->toBe(5)
        ->and(Fx::db()->table('project_columns')->where('tenant_id', $empty)->count())->toBe(0);

    $rows = Fx::db()->table('tasks')->get()->keyBy('id');
    foreach ([$first => 1024, $deleted => 2048, $third => 3072, $done => 1024, ...array_fill_keys($others, 1024)] as $id => $position) {
        $row = $rows[$id];
        expect([$row->column_id, $row->position, $row->board_version])->toBe([Fx::columnOf($row->project_id, $row->status), $position, 1])
            ->and((string) $row->updated_at)->toStartWith('2026-01-01');
    }

    // The owner is under the policies again, with no tenant left set.
    expect(DB::connection('pgsql_migrate')->table('project_columns')->count())->toBe(0);
})->group('db', 'rls');

it('knows the statuses of a task in the same order as the default columns', function () {
    expect(array_keys(ProjectColumn::DEFAULTS))->toBe(Task::STATUSES);
})->group('db');

it('holds a task to a column of its own project and its own status', function () {
    [$tenant, $project] = boardProject();
    $other = Fx::project($tenant, Fx::workspace($tenant, 'WS-2'), 'PRJ-2');
    $task = Fx::task($tenant, $project);
    $write = fn (array $values) => Fx::sqlState(fn () => Fx::db()->table('tasks')->where('id', $task)->update($values));

    expect($write(['status' => 'DONE']))->toBe('23503')
        ->and($write(['column_id' => Fx::columnOf($project, 'DONE')]))->toBe('23503')
        ->and($write(['column_id' => Fx::columnOf($other, 'TODO')]))->toBe('23503')
        ->and($write(['column_id' => null]))->toBe('23502')
        ->and($write(['status' => 'DONE', 'column_id' => Fx::columnOf($project, 'DONE')]))->toBeNull()
        // A second column of the same status is as good as the first.
        ->and($write(['column_id' => Fx::projectColumn($tenant, $project, 'Đã phát hành', 'DONE')]))->toBeNull();
})->group('db');

it('keeps a column that still has a task, a deleted one too, and its status with it', function (bool $deleted) {
    [$tenant, $project] = boardProject();
    $task = Fx::task($tenant, $project, $deleted ? ['deleted_at' => now()] : []);
    $column = Fx::db()->table('project_columns')->where('id', Fx::columnOf($project, 'TODO'));

    expect(Fx::sqlState(fn () => (clone $column)->update(['status' => 'DONE'])))->toBe('23503')
        ->and(Fx::sqlState(fn () => (clone $column)->delete()))->toBe('23503');
    Fx::db()->table('tasks')->where('id', $task)->delete();
    expect(Fx::sqlState(fn () => (clone $column)->delete()))->toBeNull();
})->with(['live task' => [false], 'deleted task' => [true]])->group('db');

it('gives one place of a column to one live task, and none to a deleted one', function () {
    [$tenant, $project] = boardProject();
    $first = Fx::task($tenant, $project, ['position' => 1024]);

    expect(Fx::sqlState(fn () => Fx::task($tenant, $project, ['position' => 1024])))->toBe('23505')
        ->and(Fx::sqlState(fn () => Fx::task($tenant, $project, ['position' => 1024, 'status' => 'DONE'])))->toBeNull()
        ->and(Fx::sqlState(fn () => Fx::task($tenant, $project, ['position' => 0])))->toBe('23514')
        ->and(Fx::sqlState(fn () => Fx::task($tenant, $project, ['board_version' => 0])))->toBe('23514');

    Fx::db()->table('tasks')->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::task($tenant, $project, ['position' => 1024])))->toBeNull();
})->group('db');

it('keeps the names of columns unique in a project whatever their case, and refuses an unknown status', function () {
    [$tenant, $project] = boardProject();

    expect(Fx::sqlState(fn () => Fx::projectColumn($tenant, $project, 'HOÀN THÀNH')))->toBe('23505')
        ->and(Fx::sqlState(fn () => Fx::projectColumn($tenant, $project, 'Chờ khách')))->toBeNull()
        ->and(Fx::sqlState(fn () => Fx::projectColumn($tenant, $project, 'Lạ', 'BLOCKED')))->toBe('23514');
})->group('db');

it('lets one statement turn the order of the columns round, and never two columns in one place', function () {
    [, $project] = boardProject();
    $columns = fn () => Fx::db()->table('project_columns')->where('project_id', $project);

    expect(Fx::sqlState(fn () => $columns()->update(['position' => DB::raw('6 - position')])))->toBeNull()
        ->and($columns()->orderBy('position')->pluck('status')->all())->toBe(array_reverse(Task::STATUSES))
        ->and(Fx::sqlState(fn () => $columns()->update(['position' => 1])))->toBe('23505')
        ->and(Fx::sqlState(fn () => $columns()->where('status', 'TODO')->update(['position' => 0])))->toBe('23514');
})->group('db');
