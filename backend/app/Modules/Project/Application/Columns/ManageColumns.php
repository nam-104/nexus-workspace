<?php

namespace App\Modules\Project\Application\Columns;

use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Events\TasksChanged;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use App\Modules\Project\Infrastructure\Services\ProjectBoard;
use App\Modules\Project\Infrastructure\Services\ProjectJournal;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The columns of the Kanban board of a project. Runs inside the tenant context; the route checks project.update,
 * ProjectAccess the scope and the role.
 *
 * - Every change takes the row lock of the project for update first and reads it again: two changes run one after the
 *   other, and no task is made or given a place (ManageTasks, which locks the project too) meanwhile.
 * - The columns of an archived project do not change (409 project_archived).
 * - A name is unique in the project, letter case ignored (409 project_column_name_taken). The status of a column never
 *   changes. A project has at most ProjectColumn::MAX_PER_PROJECT columns (409 project_column_limit).
 * - Every status keeps at least one column (409 project_column_last_of_status), so a task always has somewhere to go.
 * - A column with live tasks is only deleted when another column of the same status is named to take them (409
 *   project_column_not_empty); they go behind the cards there, in their order. Deleted tasks go along, or to the first
 *   column left of the status when none is named: the database holds every task to a column.
 */
final class ManageColumns
{
    public function __construct(private readonly ProjectJournal $journal, private readonly ProjectBoard $board) {}

    /** A new column, after the ones there are. */
    public function create(Project $project, string $name, string $status): ProjectColumn
    {
        return DB::transaction(function () use ($project, $name, $status): ProjectColumn {
            $project = $this->lock($project);
            $columns = $this->board->columns($project->id);
            if ($columns->count() >= ProjectColumn::MAX_PER_PROJECT) {
                throw new BusinessException('project_column_limit', 'A project has at most '.ProjectColumn::MAX_PER_PROJECT.' columns.', 409);
            }
            $this->refuseTaken($project, $name);

            $column = new ProjectColumn([
                'project_id' => $project->id, 'name' => $name, 'status' => $status, 'position' => ($columns->last()->position ?? 0) + 1,
            ]);
            $this->save($column);
            $this->journal->record('project_column.created', $project->id, $column->id, new: [
                'project_id' => $project->id, 'name' => $name, 'status' => $status,
            ]);

            return $column->refresh();
        });
    }

    /** Another name for the column. The same name writes nothing. */
    public function rename(Project $project, string $columnId, string $name): ProjectColumn
    {
        return DB::transaction(function () use ($project, $columnId, $name): ProjectColumn {
            $project = $this->lock($project);
            $column = $this->find($project, $columnId);
            $from = $column->name;
            if ($from === $name) {
                return $column;
            }
            $this->refuseTaken($project, $name, $column->id);

            $this->save($column->fill(['name' => $name]));
            $this->journal->record('project_column.updated', $project->id, $column->id, ['name' => $from], ['name' => $name]);

            return $column;
        });
    }

    /**
     * Puts the columns in the order of the ids, which are all the columns of the project: a set that differs was read
     * before somebody added or deleted one (409 project_columns_changed). The same order writes nothing.
     *
     * @param  list<string>  $ids  without repeats
     * @return Collection<int, ProjectColumn> in the new order
     */
    public function reorder(Project $project, array $ids): Collection
    {
        return DB::transaction(function () use ($project, $ids): Collection {
            $project = $this->lock($project);
            $columns = $this->board->columns($project->id);
            $ids = array_map(strtolower(...), $ids);
            $from = $columns->modelKeys();
            if (count($ids) !== count($from) || array_diff($from, $ids) !== []) {
                throw new BusinessException('project_columns_changed', 'The columns of this project have changed. Load them again.', 409);
            }
            if ($ids === $from) {
                return $columns;
            }

            $this->board->orderColumns($project->id, $ids);
            $this->journal->record('project.columns_reordered', $project->id, $project->id, ['column_ids' => $from], ['column_ids' => $ids]);

            return $this->board->columns($project->id);
        });
    }

    public function delete(Project $project, string $columnId, ?string $targetId): void
    {
        DB::transaction(function () use ($project, $columnId, $targetId): void {
            $project = $this->lock($project);
            $column = $this->find($project, $columnId);
            $others = $this->board->columns($project->id)->where('status', $column->status)->where('id', '!=', $column->id);

            $first = $others->first()
                ?? throw new BusinessException('project_column_last_of_status', 'This is the last column of its status. Every status keeps at least one.', 409);
            $target = $targetId === null ? null : $others->firstWhere('id', strtolower($targetId))
                ?? throw new BusinessException('project_column_target_invalid', 'The tasks can only go to another column of this project with the same status.', 422);
            $cards = $this->board->cardIds($column);
            if ($target === null && $cards !== []) {
                throw new BusinessException('project_column_not_empty', 'This column still has tasks. Name a column of the same status to take them.', 409);
            }

            $moved = $this->board->empty($column, $target ?? $first);
            $column->delete();
            $this->journal->record('project_column.deleted', $project->id, $column->id, [
                'project_id' => $project->id, 'name' => $column->name, 'status' => $column->status,
                'task_count' => $moved, 'moved_to_column_id' => $target?->id,
            ], about: $target === null ? [] : ['moved_to_column' => $target->name], tasks: $target === null ? null : new TasksChanged(
                'task.moved', $cards, ['column_id' => $column->id, 'column' => $column->name], ['column_id' => $target->id, 'column' => $target->name],
            ));
        });
    }

    /** The project read again with its row locked, live (404 otherwise) and not archived. */
    private function lock(Project $project): Project
    {
        $project = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
        if ($project->status === ProjectStatus::ARCHIVED) {
            throw new BusinessException('project_archived', 'This project is archived. Restore it first.', 409);
        }

        return $project;
    }

    /** The column of this project; one of another project is a 404 like one that does not exist. */
    private function find(Project $project, string $columnId): ProjectColumn
    {
        return ProjectColumn::query()->where('project_id', $project->id)->whereKey($columnId)->firstOrFail();
    }

    private function refuseTaken(Project $project, string $name, ?string $exceptId = null): void
    {
        $taken = ProjectColumn::query()
            ->where('project_id', $project->id)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
        if ($taken) {
            throw self::nameTaken($name);
        }
    }

    private function save(ProjectColumn $column): void
    {
        try {
            $column->save();
        } catch (QueryException $e) {
            // The unique index on names, should a writer outside this use case have raced us.
            throw $e->getCode() === '23505' ? self::nameTaken($column->name) : $e;
        }
    }

    private static function nameTaken(string $name): BusinessException
    {
        return new BusinessException('project_column_name_taken', "Another column of this project is already called [{$name}].", 409);
    }
}
