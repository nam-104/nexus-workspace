<?php

namespace App\Modules\Identity\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResetPasswordRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:254'],
            'token' => ['required', 'string', 'max:200'],
            // Length matters more than composition; the upper bound keeps one request from making the server hash a huge value.
            'password' => ['required', 'string', 'min:12', 'max:1024'],
            // A field of its own (not the "confirmed" rule) so the API documentation lists it as required.
            'password_confirmation' => ['required', 'string', 'same:password'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'email' => ['description' => 'The e-mail address of the account (as in the link).', 'example' => 'user@example.com'],
            'token' => ['description' => 'The token from the link in the e-mail.', 'example' => str_repeat('ab', 32)],
            'password' => ['description' => 'The new password, at least 12 characters.', 'example' => 'a long new password'],
            'password_confirmation' => ['description' => 'The new password again.', 'example' => 'a long new password'],
        ];
    }
}
