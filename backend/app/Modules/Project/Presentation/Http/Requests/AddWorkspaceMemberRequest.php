<?php

namespace App\Modules\Project\Presentation\Http\Requests;

use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AddWorkspaceMemberRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'uuid'],
            'role' => ['required', 'string', Rule::in(WorkspaceMember::ROLES)],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'user_id' => ['description' => 'The person to put in the workspace, an ACTIVE member of the tenant (the id `GET /members` gives).', 'example' => '0198a1c2-0000-7000-8000-000000000010'],
            'role' => ['description' => 'Their role in the workspace: OWNER, MEMBER or VIEWER.', 'example' => 'MEMBER'],
        ];
    }
}
