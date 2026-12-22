<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AddProjectMemberRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'uuid'],
            'role' => ['required', 'string', Rule::in(ProjectMember::ROLES)],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'user_id' => ['description' => "The person to put in the project, an active member of the project's workspace (any role there).", 'example' => '0198a1c2-0000-7000-8000-000000000011'],
            'role' => ['description' => 'Their role in the project: MANAGER, MEMBER or VIEWER.', 'example' => 'MEMBER'],
        ];
    }
}
