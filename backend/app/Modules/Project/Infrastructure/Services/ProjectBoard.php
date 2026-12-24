<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The places on the Kanban board of a project of the current tenant. Whoever writes a place read here holds the project's
 * row lock for update, so two cards never get the same one.
 */
final class ProjectBoard
{
    /** The room left between two cards of a column, so that one fits between them without moving the others. */
    public const STEP = 1024;

    public function addDefaultColumns(string $projectId): void
    {
        $position = 0;
        foreach (ProjectColumn::DEFAULTS as $status => $name) {
            ProjectColumn::query()->create(['project_id' => $projectId, 'name' => $name, 'status' => $status, 'position' => ++$position]);
        }
    }

    /**
     * The place after the last live card of the first column of the status.
     *
     * @return array{column_id: string, position: int}
     */
    public function endOf(string $projectId, string $status): array
    {
        $column = ProjectColumn::query()->where('project_id', $projectId)->where('status', $status)->orderBy('position')->firstOrFail();

        return ['column_id' => $column->id, 'position' => $this->lastPosition($column) + self::STEP];
    }

    /** @return Collection<int, ProjectColumn> the columns of the project in the order of the board */
    public function columns(string $projectId): Collection
    {
        return ProjectColumn::query()->where('project_id', $projectId)->orderBy('position')->get();
    }

    /**
     * Numbers the columns from 1 in the order of the ids, in one statement: their places are unique at the end of each.
     *
     * @param  list<string>  $ids  every column of the project
     */
    public function orderColumns(string $projectId, array $ids): void
    {
        DB::update(
            'UPDATE project_columns SET position = array_position(?::uuid[], id), updated_at = ? WHERE project_id = ?',
            ['{'.implode(',', $ids).'}', now(), $projectId],
        );
    }

    /** Whether live tasks are in the column. */
    public function hasCards(ProjectColumn $column): bool
    {
        return Task::query()->where('project_id', $column->project_id)->where('column_id', $column->id)->exists();
    }

    /**
     * Moves every task out of the column into $target, one of the same project and status: the live ones behind the cards
     * there, in their order, the deleted ones as they are (they hold no place, but the foreign key holds them).
     *
     * @return int the number of live tasks moved
     */
    public function empty(ProjectColumn $column, ProjectColumn $target): int
    {
        $moved = DB::update(<<<'SQL'
            UPDATE tasks t
            SET column_id = ?, position = ?::bigint + n.place * ?::bigint, board_version = t.board_version + 1, updated_at = ?
            FROM (SELECT id, row_number() OVER (ORDER BY position) AS place FROM tasks WHERE project_id = ? AND column_id = ? AND deleted_at IS NULL) n
            WHERE n.id = t.id
            SQL, [$target->id, $this->lastPosition($target), self::STEP, now(), $column->project_id, $column->id]);
        Task::onlyTrashed()->where('project_id', $column->project_id)->where('column_id', $column->id)->toBase()->update(['column_id' => $target->id]);

        return $moved;
    }

    /** The position of the last live card of the column, 0 when it has none. */
    private function lastPosition(ProjectColumn $column): int
    {
        $last = Task::query()->where('project_id', $column->project_id)->where('column_id', $column->id)->max('position');

        return is_numeric($last) ? (int) $last : 0;
    }
}
