<?php

namespace App\Modules\Project\Infrastructure\Services;

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;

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
        $last = Task::query()->where('project_id', $projectId)->where('column_id', $column->id)->max('position');

        return ['column_id' => $column->id, 'position' => (is_numeric($last) ? (int) $last : 0) + self::STEP];
    }
}
