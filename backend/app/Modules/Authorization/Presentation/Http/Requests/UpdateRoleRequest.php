<?php

namespace App\Modules\Authorization\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRoleRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            // The code is fixed once the role exists.
            'code' => ['prohibited'],
            'is_system' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'The new name of the role.', 'example' => 'People team'],
            'code' => ['description' => 'Not accepted: the code of a role never changes.', 'example' => null],
            'is_system' => ['description' => 'Not accepted.', 'example' => null],
        ];
    }
}
