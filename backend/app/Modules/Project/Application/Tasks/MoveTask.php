<?php

namespace App\Modules\Project\Application\Tasks;

use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Services\ProjectBoard;
use App\Modules\Project\Infrastructure\Services\ProjectJournal;
use App\Modules\Project\Infrastructure\Services\SprintLog;
use App\Modules\Project\Infrastructure\Services\TaskReader;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Puts a card at a place on the board of its project: in a column, right after another card or on top. Runs inside the
 * tenant context; the route checks task.update, TaskAccess the scope, the role and that the caller sees the other card.
 *
 * - The project's row lock is taken for update first, then the task's, as in ManageTasks: moves in one project run one
 *   after the other, so two cards never get the same place.
 * - The caller sends the board_version they saw. When the card has changed its place since, or the card to put it after
 *   is not in the column any more, their board is old: 409 task_move_conflict, and nothing is written.
 * - The column must be one of the task's project (422 task_column_invalid otherwise). The task takes its status.
 * - A card that is already there writes nothing. Another place in the same column is no change of the task: it writes no
 *   audit entry and leaves updated_at. Another column does both.
 */
final class MoveTask
{
    public function __construct(
        private readonly ProjectJournal $journal,
        private readonly ProjectBoard $board,
        private readonly TaskReader $reader,
        private readonly SprintLog $sprints,
    ) {}

    /** @param  string|null  $afterId  the card to put it after, null for the top of the column */
    public function move(Task $task, string $columnId, ?string $afterId, int $boardVersion): Task
    {
        DB::transaction(function () use ($task, $columnId, $afterId, $boardVersion): void {
            $project = Project::query()->whereKey($task->project_id)->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(Task::class);
            if ($project->status === ProjectStatus::ARCHIVED) {
                throw new BusinessException('project_archived', 'This project is archived. Restore it first.', 409);
            }
            $task = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($task->board_version !== $boardVersion) {
                throw self::conflict();
            }
            $to = ProjectColumn::query()->where('project_id', $project->id)->whereKey($columnId)->first()
                ?? throw new BusinessException('task_column_invalid', 'A task can only be moved to a column of its own project.', 422);
            $after = $afterId === null ? null : Task::query()->where('project_id', $project->id)->where('column_id', $to->id)->whereKey($afterId)->first()
                ?? throw self::conflict();

            $position = $this->board->placeAfter($to, $after, $task);
            if ($position === null) {
                return;
            }

            $was = SprintLog::stateOf($task);
            $from = ['column_id' => $task->column_id, 'status' => $task->status];
            $task->forceFill(['column_id' => $to->id, 'status' => $to->status, 'position' => $position, 'board_version' => $task->board_version + 1]);
            $task->timestamps = $from['column_id'] !== $to->id;
            $task->save();
            $this->sprints->change($task, $was, SprintLog::stateOf($task));

            if ($from['column_id'] !== $to->id) {
                // With the names, as a column can be renamed or deleted later.
                $name = ProjectColumn::query()->whereKey($from['column_id'])->value('name');
                $this->journal->record('task.moved', $project->id, $task->id, [...$from, 'column' => $name], ['column_id' => $to->id, 'status' => $to->status, 'column' => $to->name]);
            }
        });

        return $this->reader->find($task->id) ?? throw (new ModelNotFoundException)->setModel(Task::class);
    }

    private static function conflict(): BusinessException
    {
        return new BusinessException('task_move_conflict', 'The board has changed since it was loaded. Load it again.', 409);
    }
}
