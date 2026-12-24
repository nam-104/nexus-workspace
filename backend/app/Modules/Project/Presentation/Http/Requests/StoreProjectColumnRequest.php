<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectColumnRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'status' => ['required', 'string', Rule::in(Task::STATUSES)],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'The name, at most 50 characters, unique in the project (letter case ignored).', 'example' => 'Released'],
            'status' => ['description' => 'The status of the tasks in the column. It never changes afterwards.', 'example' => 'DONE'],
        ];
    }
}
