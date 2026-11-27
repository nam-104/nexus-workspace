<?php

namespace App\Modules\Organization\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePositionRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'code' => ['required', 'string', 'regex:/^[A-Z0-9][A-Z0-9_-]{0,49}$/'],
            // Strict: a JSON number, not a text and not true.
            'level' => ['nullable', 'integer:strict', 'between:1,99'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Name shown to people.', 'example' => 'Senior developer'],
            'code' => ['description' => 'Short identifier, unique among the live positions of the workspace: upper-case letters, digits, "_" and "-", 1 to 50 characters, starting with a letter or digit.', 'example' => 'DEV-SR'],
            'level' => ['description' => 'Rank for ordering, a whole number from 1 to 99. Defaults to 1.', 'example' => 5, 'required' => false],
        ];
    }
}
