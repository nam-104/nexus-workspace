<?php

namespace App\Modules\Tenant\Presentation\Http\Requests;

use App\Shared\Support\Normalizers\EmailNormalizer;
use Illuminate\Foundation\Http\FormRequest;

class StoreInvitationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => EmailNormalizer::normalize($email)]);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'max:255', 'email:rfc'],
            'full_name' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'role_ids' => ['sometimes', 'array', 'max:10'],
            'role_ids.*' => ['required', 'uuid', 'distinct'],
            'link_employee_by_email' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'email' => ['description' => 'Where the invitation is sent. Compared in lower case.', 'example' => 'binh@example.com'],
            'full_name' => ['description' => 'The name of the person. Used only when they have no account yet; for an address that already has one it is ignored (the answer is the same either way).', 'example' => 'Binh Tran'],
            'role_ids' => ['description' => 'Roles the person gets when they accept, at most 10. Needs `role.assign` besides `member.invite`, and the role rules of the role screens apply.', 'example' => ['0198a1c2-0000-7000-8000-000000000010'], 'required' => false],
            'link_employee_by_email' => ['description' => 'Link the person to the employee with the same e-mail address when they accept. Needs `member.update` and `employee.view` besides `member.invite`. The invitation is accepted even when no employee can be linked then.', 'example' => false, 'required' => false],
        ];
    }
}
