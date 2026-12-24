<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateProjectRequest extends FormRequest
{
    private const FIELDS = ['name', 'description'];

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // Only the fields sent change; description may be sent as null to clear it. The code and the workspace never
        // change, and the status has its own endpoints.
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000', 'not_regex:/\x00/'],
            'code' => ['prohibited'],
            'workspace_id' => ['prohibited'],
            'status' => ['prohibited'],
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
            if ($validator->errors()->isEmpty() && $this->changes() === []) {
                $validator->errors()->add('name', 'Send at least one of name and description.');
            }
        }];
    }

    /**
     * The fields sent, as they are to be written.
     *
     * @return array{name?: string, description?: string|null}
     */
    public function changes(): array
    {
        /** @var array{name?: string, description?: string|null} */
        return array_intersect_key($this->all(), array_flip(self::FIELDS));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'New name shown to people.', 'example' => 'Mobile app 2.1'],
            'description' => ['description' => 'New description, or null to clear it.', 'example' => null],
            'code' => ['description' => 'Not accepted: the code of a project never changes.', 'example' => null],
            'workspace_id' => ['description' => 'Not accepted: a project stays in its workspace.', 'example' => null],
            'status' => ['description' => 'Not accepted: use POST /projects/{project}/status, /archive or /restore.', 'example' => null],
        ];
    }
}
