<?php

// One of the processes that change the same board at the same time (tests/Auth/BoardRaceTest.php). It starts the real
// application, waits at a gate until every process is there, does its moves through the use cases, each in its own
// transaction like a request, and prints what became of them as JSON.
//
//   php tests/Support/board-racer.php '{"mode": "same"|"mixed"|"sprints", "tenant": "...", "project": "...", "user": "...", "seed": 1, "rounds": 30}'

use App\Modules\Project\Application\Columns\ManageColumns;
use App\Modules\Project\Application\Sprints\ManageSprints;
use App\Modules\Project\Application\Tasks\ManageTasks;
use App\Modules\Project\Application\Tasks\MoveTask;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use App\Modules\Project\Infrastructure\Persistence\Models\Sprint;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/**
 * @template T
 *
 * @param  Closure(string): T  $do
 * @return T
 */
function raceAs(string $tenant, Closure $do): mixed
{
    return app(TenantContext::class)->run($tenant, $do);
}

/** @var array{mode: string, tenant: string, project: string, user: string, seed: int, rounds: int} $job */
$job = json_decode((string) $_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
mt_srand($job['seed']);
$done = ['written' => 0, 'same' => 0, 'conflicts' => 0, 'created' => 0, 'errors' => []];

/** One move; the card counts as moved when its version has gone up by exactly one. */
$move = function (string $card, string $column, ?string $after, int $version) use ($job, &$done): void {
    try {
        $now = raceAs($job['tenant'], fn () => app(MoveTask::class)->move(Task::query()->findOrFail($card), $column, $after, $version))->board_version;
        match ($now - $version) {
            1 => $done['written']++,
            0 => $done['same']++,
            default => $done['errors'][] = "version {$version} became {$now}",
        };
    } catch (BusinessException $e) {
        $e->errorCode === 'task_move_conflict' ? $done['conflicts']++ : $done['errors'][] = $e->errorCode;
    }
};

// The gate: the test holds this lock until every process waits for it.
DB::select('select pg_advisory_lock_shared(hashtext(?))', ['board-race']);

try {
    if ($job['mode'] === 'same') {
        // Every process has loaded the same board and drags the same cards, each once.
        $target = raceAs($job['tenant'], fn () => ProjectColumn::query()->where('project_id', $job['project'])->where('status', 'DONE')->sole()->id);
        foreach (raceAs($job['tenant'], fn () => Task::query()->where('project_id', $job['project'])->orderBy('number')->pluck('id')->all()) as $card) {
            $move($card, $target, null, 1);
        }
    } elseif ($job['mode'] === 'sprints') {
        // Some start and complete the sprints while others put tasks in them and finish tasks. What a process read is old by
        // the time it acts, so a refusal is as good an answer as a success; anything else is an error.
        $refusals = ['sprint_already_active', 'sprint_not_planned', 'sprint_not_active', 'sprint_target_invalid', 'sprint_completed'];
        foreach (range(1, $job['rounds']) as $round) {
            [$project, $sprints, $cards] = raceAs($job['tenant'], fn () => [
                Project::query()->findOrFail($job['project']),
                Sprint::query()->where('project_id', $job['project'])->pluck('status', 'id')->all(),
                Task::query()->where('project_id', $job['project'])->get()->all(),
            ]);
            $planned = array_keys($sprints, Sprint::PLANNED, true);
            $running = array_search(Sprint::ACTIVE, $sprints, true);
            $any = fn (array $ids): ?string => $ids === [] || mt_rand(0, 3) === 0 ? null : $ids[mt_rand(0, count($ids) - 1)];
            $card = $cards[mt_rand(0, count($cards) - 1)];
            // Each process at another turn: one changes the sprint while the others change tasks.
            $turn = ($round + $job['seed']) % 4;
            try {
                raceAs($job['tenant'], fn () => match (true) {
                    $turn === 2 => app(ManageTasks::class)->changeStatus($card, Task::STATUSES[mt_rand(0, count(Task::STATUSES) - 1)]),
                    $turn !== 0 => app(ManageTasks::class)->update($card, ['sprint_id' => $any(array_keys($sprints))]),
                    is_string($running) => app(ManageSprints::class)->complete($project, $running, $any($planned)),
                    $planned !== [] => app(ManageSprints::class)->start($project, $planned[0]),
                    default => null,
                });
                $done['written']++;
            } catch (BusinessException $e) {
                in_array($e->errorCode, $refusals, true) ? $done['conflicts']++ : $done['errors'][] = $e->errorCode;
            }
        }
    } else {
        // Every other change takes the task out of the running sprint, the others put it in.
        $sprint = raceAs($job['tenant'], fn () => Sprint::query()->where('project_id', $job['project'])->sole()->id);
        foreach (range(1, $job['rounds']) as $round) {
            // The board as a person would have it: read in one transaction, acted on in a later one.
            [$cards, $columns] = raceAs($job['tenant'], fn () => [
                Task::query()->where('project_id', $job['project'])->get(['id', 'column_id', 'board_version'])->all(),
                ProjectColumn::query()->where('project_id', $job['project'])->orderBy('position')->pluck('id')->all(),
            ]);
            $card = $cards[mt_rand(0, count($cards) - 1)];
            if ($round % 10 === 0) {
                raceAs($job['tenant'], fn () => app(ManageTasks::class)->create(Project::query()->findOrFail($job['project']), ['title' => "made by {$job['seed']}"], null, $job['user']));
                $done['created']++;
            } elseif ($round % 7 === 0) {
                raceAs($job['tenant'], fn () => app(ManageTasks::class)->update(Task::query()->findOrFail($card->id), ['title' => "renamed by {$job['seed']}, {$round}", 'sprint_id' => $round % 2 === 0 ? null : $sprint]));
            } elseif ($round % 9 === 0) {
                shuffle($columns);
                raceAs($job['tenant'], fn () => app(ManageColumns::class)->reorder(Project::query()->findOrFail($job['project']), $columns));
            } else {
                // Two columns only, so the processes keep meeting.
                $column = $cards[mt_rand(0, count($cards) - 1)]->column_id;
                $there = array_values(array_filter($cards, fn (Task $other) => $other->column_id === $column && $other->id !== $card->id));
                $after = $there === [] || mt_rand(0, 2) === 0 ? null : $there[mt_rand(0, count($there) - 1)]->id;
                $move($card->id, $column, $after, $card->board_version);
            }
        }
    }
} catch (Throwable $e) {
    $done['errors'][] = $e::class.': '.$e->getMessage();
}

echo json_encode($done, JSON_THROW_ON_ERROR);
