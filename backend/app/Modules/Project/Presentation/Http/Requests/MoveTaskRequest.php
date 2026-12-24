<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MoveTaskRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'column_id' => ['required', 'uuid'],
            // Null is the top of the column, so leaving it out is a mistake and not a default.
            'after_task_id' => ['present', 'nullable', 'uuid'],
            'board_version' => ['required', 'integer', 'min:1'],
        ];
    }

    public function afterId(): ?string
    {
        $id = $this->validated('after_task_id');

        return is_string($id) ? $id : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'column_id' => ['description' => 'The column to put the task in, one of its project. The task takes the status of the column.', 'example' => '0198a1c2-0000-7000-8000-0000000000a0'],
            'after_task_id' => ['description' => 'The task of that column to put it right after, or null for the top.', 'example' => '0198a1c2-0000-7000-8000-000000000081'],
            'board_version' => ['description' => 'The board_version of the task as it was loaded.', 'example' => 1],
        ];
    }
}
