<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProjectColumnRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // The status never changes, and the order has its own endpoint.
        return [
            'name' => ['required', 'string', 'max:50', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'status' => ['prohibited'],
            'position' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'New name, unique in the project (letter case ignored).', 'example' => 'Shipped'],
            'status' => ['description' => 'Not accepted: the status of a column never changes.', 'example' => 'No-example'],
            'position' => ['description' => 'Not accepted: use the order endpoint.', 'example' => 'No-example'],
        ];
    }
}
