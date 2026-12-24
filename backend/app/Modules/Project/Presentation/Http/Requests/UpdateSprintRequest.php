<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateSprintRequest extends FormRequest
{
    private const FIELDS = ['name', 'goal', 'start_date', 'end_date'];

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // Only the fields sent change; goal may be sent as null to clear it. The status has its own endpoints.
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'goal' => ['sometimes', 'nullable', 'string', 'max:2000', 'not_regex:/\x00/'],
            'start_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'end_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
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
                $validator->errors()->add('name', 'Send at least one of name, goal, start_date and end_date.');
            }
        }];
    }

    /**
     * The fields sent, as they are to be written.
     *
     * @return array{name?: string, goal?: string|null, start_date?: string, end_date?: string}
     */
    public function changes(): array
    {
        /** @var array{name?: string, goal?: string|null, start_date?: string, end_date?: string} */
        return array_intersect_key($this->all(), array_flip(self::FIELDS));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'New name.', 'example' => 'Sprint 12 · Sign-in'],
            'goal' => ['description' => 'New goal, or null to clear it.', 'example' => null],
            'start_date' => ['description' => 'New first day (YYYY-MM-DD). Not once the sprint has started.', 'example' => '2027-01-05'],
            'end_date' => ['description' => 'New last day (YYYY-MM-DD), included.', 'example' => '2027-01-18'],
            'status' => ['description' => 'Not accepted: use POST /projects/{project}/sprints/{sprint}/start.', 'example' => 'No-example'],
        ];
    }
}
