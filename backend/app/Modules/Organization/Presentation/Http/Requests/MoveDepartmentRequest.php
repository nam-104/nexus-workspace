<?php

namespace App\Modules\Organization\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MoveDepartmentRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // "present": a body without the key is a mistake, not a move to the root.
        return [
            'parent_id' => ['present', 'nullable', 'uuid'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'parent_id' => ['description' => 'The department to move it under, or null to make it a root department (needs the whole workspace in scope). Always send it.', 'example' => '0198a1c2-0000-7000-8000-000000000020'],
        ];
    }
}
