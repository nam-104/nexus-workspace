<?php

namespace App\Modules\Identity\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:254'],
            // The upper bound keeps one request from making the server hash a huge value.
            'password' => ['required', 'string', 'max:1024'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'email' => ['description' => 'The e-mail address of the account.', 'example' => 'user@example.com'],
            'password' => ['description' => 'The password.', 'example' => 'a long password'],
        ];
    }
}
