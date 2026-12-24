<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSprintRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'goal' => ['nullable', 'string', 'max:2000', 'not_regex:/\x00/'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'status' => ['prohibited'],
        ];
    }

    /**
     * @return array{name: string, goal?: string|null, start_date: string, end_date: string}
     */
    public function sprint(): array
    {
        /** @var array{name: string, goal?: string|null, start_date: string, end_date: string} */
        return $this->validated();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'The name, at most 100 characters.', 'example' => 'Sprint 12'],
            'goal' => ['description' => 'What the sprint is to reach, at most 2000 characters.', 'example' => 'People sign in with a passkey.'],
            'start_date' => ['description' => 'The first day (YYYY-MM-DD).', 'example' => '2027-01-04'],
            'end_date' => ['description' => 'The last day (YYYY-MM-DD), included. A sprint lasts at most 90 days.', 'example' => '2027-01-17'],
            'status' => ['description' => 'Not accepted: a sprint starts PLANNED.', 'example' => 'No-example'],
        ];
    }
}
