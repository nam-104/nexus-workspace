<?php

namespace App\Modules\Identity\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class IssueTokenRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:1024'],
            // A label for the device, shown in the list of signed-in devices; no control characters.
            'device_name' => ['required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/'],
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
            'device_name' => ['description' => 'A name for the device, to recognise its token later.', 'example' => 'Jane\'s phone'],
        ];
    }
}
