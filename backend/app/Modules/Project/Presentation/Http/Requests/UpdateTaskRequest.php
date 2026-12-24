<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTaskRequest extends FormRequest
{
    private const FIELDS = ['title', 'description', 'priority', 'due_date', 'assignee_id', 'sprint_id', 'label_ids'];

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // Only the fields sent change; description, due_date, assignee_id and sprint_id may be sent as null to clear them. The
        // project, the parent, the code and the number never change, and the status has its own endpoint.
        return [
            'title' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000', 'not_regex:/\x00/'],
            'priority' => ['sometimes', 'required', 'string', Rule::in(Task::PRIORITIES)],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:0001-01-01'],
            'assignee_id' => ['sometimes', 'nullable', 'uuid'],
            'sprint_id' => ['sometimes', 'nullable', 'uuid'],
            'label_ids' => ['sometimes', 'array', 'list', 'max:'.Task::MAX_LABELS],
            'label_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'project_id' => ['prohibited'],
            'parent_task_id' => ['prohibited'],
            'code' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    /**
     * At least one of the fields.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->changes() === []) {
                $validator->errors()->add('title', 'Send at least one of title, description, priority, due_date, assignee_id, sprint_id and label_ids.');
            }
        }];
    }

    /**
     * The fields sent, as they are to be written.
     *
     * @return array{title?: string, description?: string|null, priority?: string, due_date?: string|null, assignee_id?: string|null, sprint_id?: string|null, label_ids?: list<string>}
     */
    public function changes(): array
    {
        /** @var array{title?: string, description?: string|null, priority?: string, due_date?: string|null, assignee_id?: string|null, sprint_id?: string|null, label_ids?: list<string>} */
        return array_intersect_key($this->all(), array_flip(self::FIELDS));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'title' => ['description' => 'New title.', 'example' => 'Sign in with a passkey or a code'],
            'description' => ['description' => 'New details, or null to clear them.', 'example' => null],
            'priority' => ['description' => 'LOW, MEDIUM, HIGH or URGENT.', 'example' => 'URGENT'],
            'due_date' => ['description' => 'New due day (YYYY-MM-DD), or null to clear it.', 'example' => '2027-01-20'],
            'assignee_id' => ['description' => 'The user id of the person to give it to (an active MANAGER or MEMBER of the project), or null to give it to nobody.', 'example' => '0198a1c2-0000-7000-8000-000000000011'],
            'sprint_id' => ['description' => 'The sprint to put it in, of its project and not completed, or null for the backlog.', 'example' => '0198a1c2-0000-7000-8000-0000000000b0'],
            'label_ids' => ['description' => 'The whole set of labels the task is to have: at most 20, all of its project; an empty list takes them all off.', 'example' => ['0198a1c2-0000-7000-8000-000000000090']],
            'parent_task_id' => ['description' => 'Not accepted: a subtask stays under its parent.', 'example' => null],
            'project_id' => ['description' => 'Not accepted: a task stays in its project.', 'example' => null],
            'code' => ['description' => 'Not accepted: the code of a task never changes.', 'example' => null],
            'status' => ['description' => 'Not accepted: use POST /tasks/{task}/status.', 'example' => null],
        ];
    }
}
