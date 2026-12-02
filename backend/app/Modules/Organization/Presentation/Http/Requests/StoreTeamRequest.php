<?php

namespace App\Modules\Organization\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTeamRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'department_id' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Name shown to people, unique among the teams of the department (letter case does not count).', 'example' => 'Backend'],
            'department_id' => ['description' => 'The department the team belongs to, for good: it cannot be changed later.', 'example' => '0198a1c2-0000-7000-8000-000000000020'],
        ];
    }
}
