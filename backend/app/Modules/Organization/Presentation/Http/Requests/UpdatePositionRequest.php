<?php

namespace App\Modules\Organization\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePositionRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // At least one of the three; each one given is checked like when a position is created.
        return [
            'name' => ['required_without_all:code,level', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'code' => ['required_without_all:name,level', 'string', 'regex:/^[A-Z0-9][A-Z0-9_-]{0,49}$/'],
            'level' => ['required_without_all:name,code', 'integer:strict', 'between:1,99'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'New name. Send at least one of name, code and level.', 'example' => 'Lead developer', 'required' => false],
            'code' => ['description' => 'New code, not used by another live position.', 'example' => 'DEV-LEAD', 'required' => false],
            'level' => ['description' => 'New rank, a whole number from 1 to 99.', 'example' => 6, 'required' => false],
        ];
    }
}
