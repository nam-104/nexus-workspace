<?php

namespace App\Modules\Tenant\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InspectInvitationRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        // Only the size is checked here: a token that does not look like one gets the same 404 as any other wrong token.
        return ['token' => ['required', 'string', 'max:200']];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'token' => ['description' => 'The token from the link in the invitation e-mail.', 'example' => str_repeat('ab', 32)],
        ];
    }
}
