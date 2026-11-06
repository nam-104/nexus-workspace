<?php

namespace App\Modules\Authorization\Presentation\Http\Requests;

use App\Modules\Authorization\Application\Roles\AssignRoles;
use Illuminate\Foundation\Http\FormRequest;

class ReplaceMemberRolesRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // Every role the member should hold; an empty list takes them all away.
            'roles' => ['present', 'array', 'max:'.AssignRoles::MAX_ROLES_PER_MEMBER],
            'roles.*' => ['required', 'string', 'uuid', 'distinct'],
        ];
    }

    /**
     * @return list<string>
     */
    public function roleIds(): array
    {
        return array_values(array_map(fn (mixed $id) => strtolower((string) $id), (array) $this->validated('roles')));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'roles' => ['description' => 'Ids of every role the member should hold; it replaces the current ones. An empty list takes them all away. At most 20.', 'example' => ['0198a1c2-0000-7000-8000-000000000010']],
            'roles.*' => ['description' => 'A role id of this workspace.', 'example' => '0198a1c2-0000-7000-8000-000000000010'],
        ];
    }
}
