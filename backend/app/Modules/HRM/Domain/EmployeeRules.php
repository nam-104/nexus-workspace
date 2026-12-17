<?php

namespace App\Modules\HRM\Domain;

use Closure;

/**
 * The fields of an employee that can be written, and how each is checked: the one list that the requests of the API and the
 * import of a CSV file both use, so a record is judged the same way whichever way it comes in.
 */
final class EmployeeRules
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function for(bool $creating): array
    {
        $required = $creating ? ['required'] : ['sometimes', 'required'];

        return [
            'employee_code' => [...$required, 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,49}$/'],
            'full_name' => [...$required, 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/'],
            'email' => [...$required, 'string', 'max:255', 'email'],
            'phone' => ['nullable', 'string', 'max:50'],
            'joined_date' => ['nullable', 'date_format:Y-m-d'],
            'department_id' => ['nullable', 'uuid'],
            'position_id' => ['nullable', 'uuid'],
            'salary' => ['nullable', 'array:amount,currency', 'required_array_keys:amount'],
            // Strict: a JSON whole number, not a text and not a decimal.
            'salary.amount' => ['integer:strict', 'min:0'],
            'salary.currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'contract' => ['nullable', 'array:type,start_date,end_date', 'required_array_keys:type,start_date'],
            'contract.type' => ['string', 'min:1', 'max:50'],
            'contract.start_date' => ['date_format:Y-m-d'],
            'contract.end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:contract.start_date'],
            'national_id' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || NationalIdNormalizer::normalize($value) === null) {
                    $fail('The national id must have 9 or 12 digits.');
                }
            }],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'address' => ['nullable', 'string', 'max:500'],
            'bank_account' => ['nullable', 'string', 'min:1', 'max:50'],
        ];
    }
}
