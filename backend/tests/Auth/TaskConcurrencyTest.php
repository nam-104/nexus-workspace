<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Application\Columns\ManageColumns;
use App\Modules\Project\Application\Labels\ManageLabels;
use App\Modules\Project\Application\Projects\ManageProjects;
use App\Modules\Project\Application\Sprints\ManageSprints;
use App\Modules\Project\Application\Tasks\ManageTasks;
use App\Modules\Project\Application\Tasks\MoveTask;
use App\Modules\Project\Application\Workspaces\ManageWorkspaces;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-03, step 3.5: who waits for whom on the row of a project. As in TeamConcurrencyTest a real race is not
// repeatable, so the lock is held on a second connection: with a short lock_timeout, waiting is an error (SQLSTATE 55P03)
// and not waiting is a normal answer.

/**
 * What each use case answers ("waits" or "passes") while another transaction holds the row of the project with $mode.
 *
 * @return array<string, string>
 */
function taskAnswersWhileProjectHeld(string $mode): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant);
    $project = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    [$creator, $leaver, $goner] = array_map(fn () => (string) User::factory()->create()->id, range(1, 3));
    foreach ([$leaver, $goner] as $user) {
        $tu = Fx::membership($tenant, $user);
        Fx::workspaceMember($tenant, $ws, $tu);
        Fx::projectMember($tenant, $project, $tu);
    }
    $tasks = array_map(fn () => Fx::task($tenant, $project), range(1, 3));
    Fx::db()->table('projects')->where('id', $project)->update(['next_task_number' => 10]);
    $label = Fx::projectLabel($tenant, $project);
    $column = Fx::projectColumn($tenant, $project, 'spare');
    $sprints = [Fx::sprint($tenant, $project), Fx::sprint($tenant, $project), Fx::sprint($tenant, $project, null, null, 'ACTIVE')];
    $task = fn (int $i) => Task::query()->findOrFail($tasks[$i]);
    $p = fn () => Project::query()->findOrFail($project);

    $uses = [
        'make a task' => fn () => app(ManageTasks::class)->create($p(), ['title' => 'New'], null, $creator),
        'give a task' => fn () => app(ManageTasks::class)->update($task(0), ['assignee_id' => $leaver]),
        'put a task in a sprint' => fn () => app(ManageTasks::class)->update($task(0), ['sprint_id' => $sprints[2]]),
        'move a task' => fn () => app(ManageTasks::class)->changeStatus($task(1), 'DONE'),
        'drag a task' => fn () => app(MoveTask::class)->move($task(0), $column, null, 1),
        'delete a task' => fn () => app(ManageTasks::class)->delete($task(2)),
        'delete a label' => fn () => app(ManageLabels::class)->delete($p(), $label),
        'delete a column' => fn () => app(ManageColumns::class)->delete($p(), $column, null),
        'complete a sprint' => fn () => app(ManageSprints::class)->complete($p(), $sprints[2], null),
        'start a sprint' => fn () => app(ManageSprints::class)->start($p(), $sprints[0]),
        'delete a sprint' => fn () => app(ManageSprints::class)->delete($p(), $sprints[1]),
        'leave the project' => fn () => app(ManageProjects::class)->removeMember($p(), $leaver),
        'leave the workspace' => fn () => app(ManageWorkspaces::class)->removeMember(Workspace::query()->findOrFail($ws), $goner),
    ];

    config()->set('database.connections.lock_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('lock_holder');
    $holder->beginTransaction();
    try {
        $holder->select("select id from projects where id = ? {$mode}", [$project]);
        DB::statement("set lock_timeout = '200ms'");

        return array_map(function (Closure $use) use ($tenant): string {
            try {
                TenantRun::as($tenant, $use);

                return 'passes';
            } catch (QueryException $e) {
                return $e->getCode() === '55P03' ? 'waits' : throw $e;
            }
        }, $uses);
    } finally {
        DB::statement('set lock_timeout = 0');
        $holder->rollBack();
        DB::purge('lock_holder');
    }
}

it('makes everything about the tasks of a project wait while the project is being changed', function () {
    // For update: what archiving, deleting the project, numbering a task or someone leaving holds.
    expect(array_unique(array_values(taskAnswersWhileProjectHeld('for update'))))->toBe(['waits']);
})->group('auth', 'tenant');

it('lets tasks of one project change side by side, while numbering, placing, labels, columns, sprints and leaving wait for them', function () {
    // For share: what a change of another task of the project holds.
    expect(taskAnswersWhileProjectHeld('for share'))->toBe([
        'make a task' => 'waits',
        'give a task' => 'passes',
        'put a task in a sprint' => 'passes',
        'move a task' => 'waits',
        'drag a task' => 'waits',
        'delete a task' => 'passes',
        'delete a label' => 'waits',
        'delete a column' => 'waits',
        'complete a sprint' => 'waits',
        'start a sprint' => 'waits',
        'delete a sprint' => 'waits',
        'leave the project' => 'waits',
        'leave the workspace' => 'waits',
    ]);
})->group('auth', 'tenant');
