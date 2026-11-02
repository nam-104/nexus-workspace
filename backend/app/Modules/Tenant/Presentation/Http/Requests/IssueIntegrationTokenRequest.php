<?php

namespace App\Modules\Tenant\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IssueIntegrationTokenRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // A label for the integration, shown in the list; no control characters.
            'name' => ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'abilities' => ['required', 'array', 'min:1', 'max:20'],
            'abilities.*' => ['required', 'string', 'distinct', Rule::in((array) config('sanctum.integration.abilities'))],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('sanctum.integration.max_days')],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'A name for the integration, to recognise its token later.', 'example' => 'ERP sync'],
            'abilities' => ['description' => 'What the token may do inside this workspace. `*` means everything.', 'example' => ['employees:read']],
            'abilities.*' => ['description' => 'One ability from the allowed list.', 'example' => 'employees:read'],
            'expires_in_days' => ['description' => 'Days until the token expires; the default is one year and the longest is two years.', 'example' => 365],
        ];
    }
}
