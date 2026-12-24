<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreProjectLabelRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/D'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'The name, at most 50 characters, unique in the project (letter case ignored).', 'example' => 'bug'],
            'color' => ['description' => 'The color as #RRGGBB; kept in upper case.', 'example' => '#D93F0B'],
        ];
    }
}
