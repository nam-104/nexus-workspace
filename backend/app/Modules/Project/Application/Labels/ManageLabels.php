<?php

namespace App\Modules\Project\Application\Labels;

use App\Modules\Project\Domain\ProjectStatus;
use App\Modules\Project\Events\TasksChanged;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectLabel;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Persistence\Models\TaskLabel;
use App\Modules\Project\Infrastructure\Services\ProjectJournal;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The labels of a project. Runs inside the tenant context; the route checks project.update, ProjectAccess the scope and
 * the role.
 *
 * - Every change takes the row lock of the project for update first and reads it again: two changes run one after the
 *   other, and a task being given labels (ManageTasks, which locks the project too) never meets a label going away.
 * - The labels of an archived project do not change (409 project_archived).
 * - A name is unique in the project, letter case ignored (409 project_label_name_taken); the color is kept in upper case.
 * - Deleting is for good and takes the label off every task that has it.
 */
final class ManageLabels
{
    public function __construct(private readonly ProjectJournal $journal) {}

    public function create(Project $project, string $name, string $color): ProjectLabel
    {
        return DB::transaction(function () use ($project, $name, $color): ProjectLabel {
            $project = $this->lock($project);
            $this->refuseTaken($project, $name);

            $label = new ProjectLabel(['project_id' => $project->id, 'name' => $name, 'color' => strtoupper($color)]);
            $this->save($label);
            $this->journal->record('project_label.created', $project->id, $label->id, new: [
                'project_id' => $project->id, 'name' => $label->name, 'color' => $label->color,
            ]);

            return $label->refresh();
        });
    }

    /**
     * Changes the fields given (name, color); the other stays. Nothing different, nothing written.
     *
     * @param  array{name?: string, color?: string}  $changes
     */
    public function update(Project $project, string $labelId, array $changes): ProjectLabel
    {
        return DB::transaction(function () use ($project, $labelId, $changes): ProjectLabel {
            $project = $this->lock($project);
            $label = $this->find($project, $labelId);
            if (isset($changes['color'])) {
                $changes['color'] = strtoupper($changes['color']);
            }

            $old = [];
            $new = [];
            foreach ($changes as $field => $value) {
                if ($label->getAttribute($field) !== $value) {
                    $old[$field] = $label->getAttribute($field);
                    $new[$field] = $value;
                }
            }
            if ($new === []) {
                return $label;
            }
            if (isset($new['name'])) {
                $this->refuseTaken($project, $new['name'], $label->id);
            }

            $this->save($label->fill($new));
            $this->journal->record('project_label.updated', $project->id, $label->id, $old, $new, about: ['name' => $label->name]);

            return $label;
        });
    }

    public function delete(Project $project, string $labelId): void
    {
        DB::transaction(function () use ($project, $labelId): void {
            $project = $this->lock($project);
            $label = $this->find($project, $labelId);

            $tasks = TaskLabel::query()->where('project_id', $project->id)->where('label_id', $label->id)->count();
            $live = Task::query()->where('project_id', $project->id)->whereIn('id', TaskLabel::query()->where('label_id', $label->id)->select('task_id'))->pluck('id')->all();
            $label->delete(); // its rows in task_labels go with it (foreign key)
            $this->journal->record('project_label.deleted', $project->id, $label->id, [
                'project_id' => $project->id, 'name' => $label->name, 'color' => $label->color, 'task_count' => $tasks,
            ], tasks: new TasksChanged('task.updated', array_values(array_map(strval(...), $live)), ['label' => $label->name], ['label' => null]));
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

    /** The label of this project; one of another project is a 404 like one that does not exist. */
    private function find(Project $project, string $labelId): ProjectLabel
    {
        return ProjectLabel::query()->where('project_id', $project->id)->whereKey($labelId)->firstOrFail();
    }

    private function refuseTaken(Project $project, string $name, ?string $exceptId = null): void
    {
        $taken = ProjectLabel::query()
            ->where('project_id', $project->id)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
        if ($taken) {
            throw self::nameTaken($name);
        }
    }

    private function save(ProjectLabel $label): void
    {
        try {
            $label->save();
        } catch (QueryException $e) {
            // The unique index on names, should a writer outside this use case have raced us.
            throw $e->getCode() === '23505' ? self::nameTaken($label->name) : $e;
        }
    }

    private static function nameTaken(string $name): BusinessException
    {
        return new BusinessException('project_label_name_taken', "Another label of this project is already called [{$name}].", 409);
    }
}
