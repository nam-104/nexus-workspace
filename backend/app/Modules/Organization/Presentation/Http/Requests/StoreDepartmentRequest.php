<?php

namespace App\Modules\Organization\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreDepartmentRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'code' => ['required', 'string', 'regex:/^[A-Z0-9][A-Z0-9_-]{0,49}$/'],
            'parent_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Name shown to people.', 'example' => 'Sales'],
            'code' => ['description' => 'Short identifier, unique among the live departments of the workspace: upper-case letters, digits, "_" and "-", 1 to 50 characters, starting with a letter or digit.', 'example' => 'SALES'],
            'parent_id' => ['description' => 'The department it goes under; leave out or null for a root department (needs the whole workspace in scope).', 'example' => '0198a1c2-0000-7000-8000-000000000020', 'required' => false],
        ];
    }
}
