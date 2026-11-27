<?php

namespace App\Modules\Organization\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDepartmentRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // At least one of the two; where a department goes is not changed here, but by its own endpoint.
        return [
            'name' => ['required_without:code', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'code' => ['required_without:name', 'string', 'regex:/^[A-Z0-9][A-Z0-9_-]{0,49}$/'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'New name. Send at least one of name and code.', 'example' => 'Customer care', 'required' => false],
            'code' => ['description' => 'New code: upper-case letters, digits, "_" and "-", 1 to 50 characters, starting with a letter or digit, not used by another live department.', 'example' => 'CARE', 'required' => false],
        ];
    }
}
