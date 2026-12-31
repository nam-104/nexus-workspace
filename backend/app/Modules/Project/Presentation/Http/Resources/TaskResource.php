<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectLabel;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A task, as TaskReader reads it and TaskDetails completes it (assignee_name, abilities). The assignee is named by user id
 * (assignee_id), like the people of a project; due_date
 * is a day (YYYY-MM-DD), not a time. column_id, position and board_version are its place on the board: position only orders
 * the cards of one column, board_version goes back with a move.
 *
 * @property Task $resource
 */
class TaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $task = $this->resource;

        return [
            'id' => $task->id,
            'project_id' => $task->project_id,
            'parent_task_id' => $task->parent_task_id,
            'number' => $task->number,
            'code' => $task->code,
            'title' => $task->title,
            'description' => $task->description,
            'status' => $task->status,
            'sprint_id' => $task->sprint_id,
            'column_id' => $task->column_id,
            'position' => $task->position,
            'board_version' => $task->board_version,
            'priority' => $task->priority,
            'due_date' => $task->due_date?->toDateString(),
            'assignee_id' => $task->assignee_id,
            'assignee_name' => $task->assigneeName,
            'labels' => $task->labels->map(fn (ProjectLabel $label): array => ['id' => $label->id, 'name' => $label->name, 'color' => $label->color])->all(),
            'created_by' => $task->created_by,
            'created_at' => $task->created_at->toIso8601String(),
            'updated_at' => $task->updated_at->toIso8601String(),
            'abilities' => $task->abilities,
        ];
    }
}
