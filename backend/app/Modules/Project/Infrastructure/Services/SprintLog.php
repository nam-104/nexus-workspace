<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Infrastructure\Persistence\Models\Sprint;
use App\Modules\Project\Infrastructure\Persistence\Models\SprintTaskEvent;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use DateTimeInterface;

/**
 * Keeps sprint_task_events: every change in the number of tasks of a running sprint, or of those still to do, as it
 * happens. Whoever makes, changes, moves or deletes a task calls it in the same transaction, under the lock of the project
 * (for share or for update), which starting and completing a sprint wait for. So the events of a running sprint always add
 * up to its live tasks. Completing a sprint writes nothing: its numbers stay what they were.
 */
final class SprintLog
{
    /**
     * What counts of a task: its sprint, and whether it is still to do. Take it before the task changes.
     *
     * @return array{sprint: string|null, remaining: int}
     */
    public static function stateOf(Task $task): array
    {
        return ['sprint' => $task->sprint_id, 'remaining' => in_array($task->status, Task::FINISHED, true) ? 0 : 1];
    }

    /** The first events of a sprint that starts: every live task in it comes in. */
    public function start(Sprint $sprint, DateTimeInterface $at): void
    {
        $finished = implode(', ', array_fill(0, count(Task::FINISHED), '?'));

        SprintTaskEvent::query()->insertUsing(
            ['tenant_id', 'project_id', 'sprint_id', 'task_id', 'total_delta', 'remaining_delta', 'occurred_at'],
            Task::query()
                ->where('project_id', $sprint->project_id)
                ->where('sprint_id', $sprint->id)
                ->selectRaw("tenant_id, project_id, sprint_id, id, 1, CASE WHEN status IN ({$finished}) THEN 0 ELSE 1 END, ?::timestamptz", [...Task::FINISHED, $at->format('Y-m-d H:i:s.uP')]),
        );
    }

    /**
     * A task went from one state to another; null is a task that is not there (not made yet, or deleted).
     *
     * @param  array{sprint: string|null, remaining: int}|null  $from
     * @param  array{sprint: string|null, remaining: int}|null  $to
     */
    public function change(Task $task, ?array $from, ?array $to): void
    {
        $deltas = [];
        if (isset($from['sprint'])) {
            $deltas[$from['sprint']] = [-1, -$from['remaining']];
        }
        if (isset($to['sprint'])) {
            [$total, $remaining] = $deltas[$to['sprint']] ?? [0, 0];
            $deltas[$to['sprint']] = [$total + 1, $remaining + $to['remaining']];
        }
        $deltas = array_filter($deltas, fn (array $delta): bool => $delta !== [0, 0]);
        if ($deltas === []) {
            return;
        }

        $running = Sprint::query()->where('project_id', $task->project_id)->where('status', Sprint::ACTIVE)->whereKey(array_keys($deltas))->value('id');
        if (! is_string($running)) {
            return;
        }
        SprintTaskEvent::query()->create([
            'project_id' => $task->project_id, 'sprint_id' => $running, 'task_id' => $task->id,
            'total_delta' => $deltas[$running][0], 'remaining_delta' => $deltas[$running][1],
            // The time under the lock: the default of the column is when the transaction began, before it waited.
            'occurred_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
    }
}
