<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateWorkspaceRequest extends FormRequest
{
    private const FIELDS = ['code', 'name', 'description'];

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // Only the fields sent change; description may be sent as null to clear it.
        return [
            'code' => ['sometimes', 'required', 'string', 'regex:/^[A-Z0-9][A-Z0-9_-]{0,49}$/'],
            'name' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000', 'not_regex:/\x00/'],
        ];
    }

    /**
     * At least one of the fields.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->changes() === []) {
                $validator->errors()->add('name', 'Send at least one of code, name and description.');
            }
        }];
    }

    /**
     * The fields sent, as they are to be written.
     *
     * @return array{code?: string, name?: string, description?: string|null}
     */
    public function changes(): array
    {
        /** @var array{code?: string, name?: string, description?: string|null} */
        return array_intersect_key($this->all(), array_flip(self::FIELDS));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'code' => ['description' => 'New short identifier, unique among the live project workspaces of the tenant (same form as on create).', 'example' => 'MOBILE-APPS'],
            'name' => ['description' => 'New name shown to people.', 'example' => 'Mobile apps'],
            'description' => ['description' => 'New description, or null to clear it.', 'example' => null],
        ];
    }
}
