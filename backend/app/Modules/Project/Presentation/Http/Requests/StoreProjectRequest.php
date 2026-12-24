<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreProjectRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'workspace_id' => ['required', 'uuid'],
            'code' => ['required', 'string', 'regex:/^[A-Z0-9][A-Z0-9_-]{0,49}$/'],
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'description' => ['nullable', 'string', 'max:5000', 'not_regex:/\x00/'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'workspace_id' => ['description' => 'The project workspace the project belongs to, for good: it cannot be changed later.', 'example' => '0198a1c2-0000-7000-8000-000000000060'],
            'code' => ['description' => 'Short identifier, unique among the live projects of the tenant (not only of the workspace): upper-case letters, digits, "_" and "-", 1 to 50 characters, starting with a letter or digit. It cannot be changed later.', 'example' => 'MOB'],
            'name' => ['description' => 'Name shown to people.', 'example' => 'Mobile app 2.0'],
            'description' => ['description' => 'What the project is about, at most 5000 characters.', 'example' => 'The second version of the iOS and Android apps.'],
        ];
    }
}
