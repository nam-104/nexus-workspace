<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTaskRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'project_id' => ['required', 'uuid'],
            'title' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'description' => ['nullable', 'string', 'max:10000', 'not_regex:/\x00/'],
            'priority' => ['sometimes', 'required', 'string', Rule::in(Task::PRIORITIES)],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:0001-01-01'],
            'assignee_id' => ['nullable', 'uuid'],
            'parent_task_id' => ['nullable', 'uuid'],
            'sprint_id' => ['nullable', 'uuid'],
            'label_ids' => ['sometimes', 'array', 'list', 'max:'.Task::MAX_LABELS],
            'label_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ];
    }

    /**
     * The fields of the task itself, as they are to be written.
     *
     * @return array{title: string, description?: string|null, priority?: string, due_date?: string|null}
     */
    public function fields(): array
    {
        /** @var array{title: string, description?: string|null, priority?: string, due_date?: string|null} */
        return array_intersect_key($this->validated(), array_flip(['title', 'description', 'priority', 'due_date']));
    }

    public function parentId(): ?string
    {
        $parent = $this->validated('parent_task_id');

        return is_string($parent) ? $parent : null;
    }

    public function sprintId(): ?string
    {
        $sprint = $this->validated('sprint_id');

        return is_string($sprint) ? $sprint : null;
    }

    /** @return list<string> */
    public function labelIds(): array
    {
        return array_values(array_map('strval', (array) $this->validated('label_ids', [])));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'project_id' => ['description' => 'The project the task belongs to, for good: it cannot be changed later.', 'example' => '0198a1c2-0000-7000-8000-000000000070'],
            'title' => ['description' => 'What is to be done, at most 255 characters.', 'example' => 'Sign in with a passkey'],
            'description' => ['description' => 'Details, at most 10000 characters.', 'example' => null],
            'priority' => ['description' => 'LOW, MEDIUM, HIGH or URGENT; MEDIUM when left out.', 'example' => 'HIGH'],
            'due_date' => ['description' => 'The day it is due (YYYY-MM-DD), or null.', 'example' => '2027-01-15'],
            'assignee_id' => ['description' => 'The user id of the person it is given to: an active MANAGER or MEMBER of the project. Null or left out: nobody.', 'example' => '0198a1c2-0000-7000-8000-000000000011'],
            'parent_task_id' => ['description' => 'The task this one is a subtask of, for good: of the same project and no subtask itself. Null or left out: none.', 'example' => null],
            'sprint_id' => ['description' => 'The sprint it is in: of the same project and not completed. Null or left out: the backlog.', 'example' => '0198a1c2-0000-7000-8000-0000000000b0'],
            'label_ids' => ['description' => 'The labels of the task: at most 20, all of its project.', 'example' => ['0198a1c2-0000-7000-8000-000000000090']],
        ];
    }
}
