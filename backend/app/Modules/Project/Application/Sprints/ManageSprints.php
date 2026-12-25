<?php

namespace App\Modules\Project\Application\Sprints;

use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Events\TasksChanged;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Sprint;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Services\ProjectJournal;
use App\Modules\Project\Infrastructure\Services\SprintLog;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The sprints of a project. Runs inside the tenant context; the route checks project.update, ProjectAccess the scope and
 * the role.
 *
 * - Every change takes the row lock of the project for update first and reads it again, so two changes run one after the
 *   other, and no task comes into a sprint meanwhile. The sprints of an archived project do not change (409
 *   project_archived).
 * - A sprint lasts from its first to its last day, both included, at most Sprint::MAX_DAYS days (422 sprint_dates_invalid).
 *   The days of the sprints of a project that are not completed never overlap (409 sprint_dates_overlap).
 * - It goes PLANNED, ACTIVE, COMPLETED. Only a PLANNED one starts or is deleted (409 sprint_not_planned), and one of a
 *   project runs at a time (409 sprint_already_active). Starting is up to people: the days do not have to have come. The
 *   tasks in it are its first events (SprintLog); the ideal line of the burndown starts from them.
 * - The first day of a running sprint is settled (409 sprint_start_date_locked), a completed sprint is read-only (409
 *   sprint_completed).
 * - Completing the running sprint (409 sprint_not_active otherwise) moves its tasks still to do to a PLANNED sprint of the
 *   project (422 sprint_target_invalid otherwise) or to the backlog; those DONE or CANCELLED stay, and so do deleted ones.
 *   Neither the board nor the status of a task changes, and the burndown keeps what was left. One audit entry names the target and counts the tasks moved.
 * - Deleting a sprint puts its tasks back in the backlog, the deleted ones too (the foreign key clears sprint_id).
 */
final class ManageSprints
{
    public function __construct(private readonly ProjectJournal $journal, private readonly SprintLog $log) {}

    /**
     * @param  array{name: string, goal?: string|null, start_date: string, end_date: string}  $data  days as YYYY-MM-DD
     */
    public function create(Project $project, array $data): Sprint
    {
        return DB::transaction(function () use ($project, $data): Sprint {
            $project = $this->lock($project);

            $sprint = new Sprint([...$data, 'project_id' => $project->id]);
            $this->checkDates($sprint);
            $this->save($sprint);
            $this->journal->record('sprint.created', $project->id, $sprint->id, new: ['project_id' => $project->id, ...self::values($sprint)]);

            return $sprint->refresh();
        });
    }

    /**
     * Changes the fields given; the others stay. Nothing different, nothing written.
     *
     * @param  array{name?: string, goal?: string|null, start_date?: string, end_date?: string}  $changes  days as YYYY-MM-DD
     */
    public function update(Project $project, string $sprintId, array $changes): Sprint
    {
        return DB::transaction(function () use ($project, $sprintId, $changes): Sprint {
            $project = $this->lock($project);
            $sprint = $this->find($project, $sprintId);
            if ($sprint->status === Sprint::COMPLETED) {
                throw new BusinessException('sprint_completed', 'This sprint is completed and does not change any more.', 409);
            }

            $before = self::values($sprint);
            $after = self::values($sprint->fill($changes));
            $new = array_filter($after, fn (?string $value, string $field) => $value !== $before[$field], ARRAY_FILTER_USE_BOTH);
            if ($new === []) {
                return $sprint;
            }
            if (isset($new['start_date']) && $sprint->status === Sprint::ACTIVE) {
                throw new BusinessException('sprint_start_date_locked', 'This sprint has started: its first day does not change any more.', 409);
            }
            if (isset($new['start_date']) || isset($new['end_date'])) {
                $this->checkDates($sprint);
            }

            $this->save($sprint);
            $this->journal->record('sprint.updated', $project->id, $sprint->id, array_intersect_key($before, $new), $new, about: ['name' => $sprint->name]);

            return $sprint;
        });
    }

    public function start(Project $project, string $sprintId): Sprint
    {
        return DB::transaction(function () use ($project, $sprintId): Sprint {
            $project = $this->lock($project);
            $sprint = $this->planned($project, $sprintId);

            $running = Sprint::query()->where('project_id', $project->id)->where('status', Sprint::ACTIVE)->first();
            if ($running !== null) {
                throw new BusinessException('sprint_already_active', 'Another sprint of this project is running. Complete it first.', 409, ['sprint_id' => $running->id]);
            }

            // Whole seconds, as the model writes started_at: the first events have the very same time.
            $now = now()->startOfSecond();
            $sprint->forceFill(['status' => Sprint::ACTIVE, 'started_at' => $now])->save();
            $this->log->start($sprint, $now);
            $this->journal->record('sprint.started', $project->id, $sprint->id, ['status' => Sprint::PLANNED], ['status' => Sprint::ACTIVE], about: ['name' => $sprint->name]);

            return $sprint->refresh();
        });
    }

    /** @param  string|null  $targetId  the sprint that takes the tasks still to do, null for the backlog */
    public function complete(Project $project, string $sprintId, ?string $targetId): Sprint
    {
        return DB::transaction(function () use ($project, $sprintId, $targetId): Sprint {
            $project = $this->lock($project);
            $sprint = $this->find($project, $sprintId);
            if ($sprint->status !== Sprint::ACTIVE) {
                throw new BusinessException('sprint_not_active', 'Only a running sprint can be completed.', 409, ['status' => $sprint->status]);
            }
            $target = $targetId === null ? null : Sprint::query()->where('project_id', $project->id)->where('status', Sprint::PLANNED)->whereKey($targetId)->first()
                ?? throw new BusinessException('sprint_target_invalid', 'The tasks can only go to a planned sprint of this project.', 422);

            $toDo = Task::query()->where('project_id', $project->id)->where('sprint_id', $sprint->id)->whereNotIn('status', Task::FINISHED);
            $ids = self::ids($toDo);
            $moved = $toDo->update(['sprint_id' => $target?->id]);
            $sprint->forceFill(['status' => Sprint::COMPLETED, 'completed_at' => now()])->save();
            $this->journal->record('sprint.completed', $project->id, $sprint->id, ['status' => Sprint::ACTIVE], [
                'status' => Sprint::COMPLETED, 'task_count' => $moved, 'moved_to_sprint_id' => $target?->id,
            ], about: ['name' => $sprint->name, 'moved_to_sprint' => $target?->name], tasks: self::taken($sprint, $ids, $target));

            return $sprint->refresh();
        });
    }

    public function delete(Project $project, string $sprintId): void
    {
        DB::transaction(function () use ($project, $sprintId): void {
            $project = $this->lock($project);
            $sprint = $this->planned($project, $sprintId);
            $ids = self::ids(Task::query()->where('project_id', $project->id)->where('sprint_id', $sprint->id));

            $sprint->delete();
            $this->journal->record('sprint.deleted', $project->id, $sprint->id, ['project_id' => $project->id, ...self::values($sprint), 'task_count' => count($ids)], tasks: self::taken($sprint, $ids, null));
        });
    }

    /**
     * The tasks of a query. Nobody else moves them before the end of the transaction: that takes the lock of the project.
     *
     * @param  Builder<Task>  $tasks
     * @return list<string>
     */
    private static function ids(Builder $tasks): array
    {
        return array_values(array_map(strval(...), $tasks->pluck('id')->all()));
    }

    /** @param  list<string>  $ids  the tasks that went from the sprint to another, or to the backlog */
    private static function taken(Sprint $from, array $ids, ?Sprint $to): TasksChanged
    {
        return new TasksChanged('task.updated', $ids, ['sprint_id' => $from->id, 'sprint' => $from->name], ['sprint_id' => $to?->id, 'sprint' => $to?->name]);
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

    /** The sprint of this project; one of another project is a 404 like one that does not exist. */
    private function find(Project $project, string $sprintId): Sprint
    {
        return Sprint::query()->where('project_id', $project->id)->whereKey($sprintId)->firstOrFail();
    }

    private function planned(Project $project, string $sprintId): Sprint
    {
        $sprint = $this->find($project, $sprintId);
        if ($sprint->status !== Sprint::PLANNED) {
            throw new BusinessException('sprint_not_planned', 'Only a planned sprint can be started or deleted.', 409, ['status' => $sprint->status]);
        }

        return $sprint;
    }

    private function checkDates(Sprint $sprint): void
    {
        [$start, $end] = [$sprint->start_date, $sprint->end_date];
        if ($end->lt($start) || $end->gte($start->copy()->addDays(Sprint::MAX_DAYS))) {
            throw new BusinessException('sprint_dates_invalid', 'A sprint ends on its first day or later, and lasts at most '.Sprint::MAX_DAYS.' days.', 422);
        }

        $other = Sprint::query()
            ->where('project_id', $sprint->project_id)
            ->where('status', '!=', Sprint::COMPLETED)
            ->where('start_date', '<=', $end->toDateString())
            ->where('end_date', '>=', $start->toDateString())
            ->when($sprint->exists, fn ($query) => $query->whereKeyNot($sprint->id))
            ->orderBy('start_date')
            ->first();
        if ($other !== null) {
            throw self::overlap(['sprint_id' => $other->id, 'start_date' => $other->start_date->toDateString(), 'end_date' => $other->end_date->toDateString()]);
        }
    }

    private function save(Sprint $sprint): void
    {
        try {
            $sprint->save();
        } catch (QueryException $e) {
            // The exclusion constraint on the days, should a writer outside this use case have raced us.
            throw $e->getCode() === '23P01' ? self::overlap() : $e;
        }
    }

    /** @param array<string, string> $details */
    private static function overlap(array $details = []): BusinessException
    {
        return new BusinessException('sprint_dates_overlap', 'Another sprint of this project that is not completed has some of these days.', 409, $details);
    }

    /**
     * What people set, as the audit log keeps it.
     *
     * @return array{name: string, goal: string|null, start_date: string, end_date: string}
     */
    private static function values(Sprint $sprint): array
    {
        return [
            'name' => $sprint->name, 'goal' => $sprint->goal,
            'start_date' => $sprint->start_date->toDateString(), 'end_date' => $sprint->end_date->toDateString(),
        ];
    }
}
