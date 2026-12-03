<?php

namespace App\Modules\Tenant\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AcceptInvitationRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:200'],
            // Whether one is needed depends on the account, which only the token tells: the use case asks for it then.
            // Length matters more than composition; the upper bound keeps one request from making the server hash a huge value.
            'password' => ['sometimes', 'string', 'min:12', 'max:1024'],
            'password_confirmation' => ['required_with:password', 'string', 'same:password'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'token' => ['description' => 'The token from the link in the invitation e-mail.', 'example' => str_repeat('ab', 32)],
            'password' => ['description' => 'The password to choose, at least 12 characters. Needed when `POST /invitations/inspect` said `needs_password`, and refused (422) for an account that already has one.', 'example' => 'a long password of my own', 'required' => false],
            'password_confirmation' => ['description' => 'The password again; sent with `password`.', 'example' => 'a long password of my own', 'required' => false],
        ];
    }
}
