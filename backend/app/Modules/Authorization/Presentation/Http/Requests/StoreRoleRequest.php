<?php

namespace App\Modules\Authorization\Presentation\Http\Requests;

use App\Modules\Authorization\Domain\SystemRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRoleRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            // A fixed identifier for code, logs and audit: it never changes after creation.
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,49}$/', Rule::notIn(array_column(SystemRole::cases(), 'value'))],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Name shown to people; can be changed later.', 'example' => 'HR manager'],
            'code' => ['description' => 'Fixed identifier: lower-case letters, digits and "_", 2 to 50 characters, starting with a letter; not owner, admin or member. It cannot be changed later.', 'example' => 'hr_manager'],
        ];
    }
}
