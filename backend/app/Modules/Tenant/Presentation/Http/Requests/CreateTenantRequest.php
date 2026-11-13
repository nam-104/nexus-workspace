<?php

namespace App\Modules\Tenant\Presentation\Http\Requests;

use App\Modules\Tenant\Domain\ReservedSlugs;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class CreateTenantRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // Names go into mail subjects and bodies: no control characters.
        $text = ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'];

        return [
            'name' => $text,
            'slug' => ['required', 'string', 'regex:'.ReservedSlugs::PATTERN, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ReservedSlugs::isReserved($value)) {
                    $fail('The slug is reserved for the platform.');
                }
            }],
            'owner_email' => ['required', 'string', 'email:rfc', 'max:255'],
            'owner_name' => $text,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'The name of the company.', 'example' => 'Acme Corp'],
            'slug' => ['description' => '3 to 40 lowercase letters, digits and single hyphens, none at either end; not a name reserved for the platform. It cannot be changed later.', 'example' => 'acme'],
            'owner_email' => ['description' => 'The email of the first owner. An existing active account becomes the owner and is told by mail; a new account is created and gets a link to choose a password.', 'example' => 'owner@acme.test'],
            'owner_name' => ['description' => 'The full name of the owner; used only when a new account has to be created.', 'example' => 'Jane Doe'],
        ];
    }
}
