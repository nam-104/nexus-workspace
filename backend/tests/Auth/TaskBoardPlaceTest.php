<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Application\Projects\ManageProjects;
use App\Modules\Project\Application\Tasks\ManageTasks;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-04, step 4.1: where a task lands on the board when it is made and when its status changes. Moving a card by
// hand comes with step 4.3.

/** @return array{string, string, string} tenant, project, user */
function placeWorld(): array
{
    $tenant = Fx::tenant();

    return [$tenant, Fx::project($tenant, Fx::workspace($tenant), 'P', 'ACTIVE'), (string) User::factory()->create()->id];
}

/**
 * The live cards of the first column of the status: title => position, in the order of the board.
 *
 * @return array<string, int>
 */
function placeCards(string $project, string $status): array
{
    return Fx::db()->table('tasks')->where('column_id', Fx::columnOf($project, $status))->whereNull('deleted_at')->orderBy('position')->pluck('position', 'title')->all();
}

function placeNew(string $tenant, string $project, string $user, string $title): string
{
    return TenantRun::as($tenant, fn () => app(ManageTasks::class)->create(Project::query()->findOrFail($project), ['title' => $title], null, $user))->id;
}

function placeStatus(string $tenant, string $task, string $status): void
{
    TenantRun::as($tenant, fn () => app(ManageTasks::class)->changeStatus(Task::query()->findOrFail($task), $status));
}

it('starts a project with the default columns, in its own tenant', function () {
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    $user = (string) User::factory()->create()->id;

    $project = TenantRun::as($tenant, fn () => app(ManageProjects::class)->create(Workspace::query()->findOrFail($ws), 'NEW', 'New', null, $user));

    $columns = Fx::db()->table('project_columns')->where('project_id', $project->id)->where('tenant_id', $tenant)->orderBy('position')->get();
    expect($columns->pluck('name', 'status')->all())->toBe(ProjectColumn::DEFAULTS)
        ->and($columns->pluck('position')->all())->toBe([1, 2, 3, 4, 5]);
})->group('auth', 'tenant');

it('puts a new task at the end of the first TODO column', function () {
    [$tenant, $project, $user] = placeWorld();
    Fx::projectColumn($tenant, $project, 'Ý tưởng', 'TODO');

    placeNew($tenant, $project, $user, 'one');
    $two = placeNew($tenant, $project, $user, 'two');
    placeNew($tenant, $project, $user, 'three');
    expect(placeCards($project, 'TODO'))->toBe(['one' => 1024, 'two' => 2048, 'three' => 3072]);

    // A deleted card in the middle leaves the others where they are.
    TenantRun::as($tenant, fn () => app(ManageTasks::class)->delete(Task::query()->findOrFail($two)));
    placeNew($tenant, $project, $user, 'four');
    expect(placeCards($project, 'TODO'))->toBe(['one' => 1024, 'three' => 3072, 'four' => 4096]);
})->group('auth');

it('moves the card to the end of the first column of the new status, and counts the move', function () {
    [$tenant, $project, $user] = placeWorld();
    Fx::projectColumn($tenant, $project, 'Đã phát hành', 'DONE');
    [$one, $two] = [placeNew($tenant, $project, $user, 'one'), placeNew($tenant, $project, $user, 'two')];
    $version = fn (string $task) => Fx::db()->table('tasks')->where('id', $task)->value('board_version');

    placeStatus($tenant, $two, 'DONE');
    placeStatus($tenant, $one, 'DONE');
    expect(placeCards($project, 'DONE'))->toBe(['two' => 1024, 'one' => 2048])
        ->and(placeCards($project, 'TODO'))->toBe([])
        ->and([$version($one), $version($two)])->toBe([2, 2]);

    // The same status moves nothing; another field is no move either.
    placeStatus($tenant, $two, 'DONE');
    TenantRun::as($tenant, fn () => app(ManageTasks::class)->update(Task::query()->findOrFail($two), ['priority' => 'HIGH']));
    expect(placeCards($project, 'DONE'))->toBe(['two' => 1024, 'one' => 2048])
        ->and($version($two))->toBe(2);

    // Back again: behind the cards that are there now.
    placeNew($tenant, $project, $user, 'three');
    placeStatus($tenant, $two, 'TODO');
    expect(placeCards($project, 'TODO'))->toBe(['three' => 1024, 'two' => 2048])
        ->and($version($two))->toBe(3);
})->group('auth');
