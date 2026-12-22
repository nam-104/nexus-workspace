<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWorkspaceMemberRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', 'string', Rule::in(WorkspaceMember::ROLES)],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'role' => ['description' => 'The new role in the workspace: OWNER, MEMBER or VIEWER.', 'example' => 'VIEWER'],
        ];
    }
}
