<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompleteSprintRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // Always sent, null too: where unfinished work goes is the caller's choice, never a default.
        return ['target_sprint_id' => ['present', 'nullable', 'uuid']];
    }

    public function targetId(): ?string
    {
        $id = $this->validated('target_sprint_id');

        return is_string($id) ? $id : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'target_sprint_id' => ['description' => 'The PLANNED sprint of the project that takes the tasks still to do, or null for the backlog. Always needed.', 'example' => '0198a1c2-0000-7000-8000-0000000000b1'],
        ];
    }
}
