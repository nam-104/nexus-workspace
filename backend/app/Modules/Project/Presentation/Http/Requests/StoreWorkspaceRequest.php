<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreWorkspaceRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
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
            'code' => ['description' => 'Short identifier, unique among the live project workspaces of the tenant: upper-case letters, digits, "_" and "-", 1 to 50 characters, starting with a letter or digit.', 'example' => 'MOBILE'],
            'name' => ['description' => 'Name shown to people.', 'example' => 'Mobile apps'],
            'description' => ['description' => 'What the workspace is for, at most 5000 characters.', 'example' => 'Everything about the iOS and Android apps.'],
        ];
    }
}
