<?php

namespace App\Modules\HRM\Presentation\Http\Requests;

use App\Modules\HRM\Domain\NationalIdNormalizer;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The fields of an employee that a request can write, and how they are checked. authorize() of the requests that extend
 * it runs before the rules: the scope of the employee and the confidential fields of the body are decided first
 * (EmployeeFieldGuard), so a caller who may not write a field never gets a 422 about it.
 */
abstract class EmployeeWriteRequest extends FormRequest
{
    /**
     * The body as it was sent: what decides which confidential fields it names, whatever their values.
     *
     * @return array<string, mixed>
     */
    protected function sentBody(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    /**
     * The validated fields; a salary without a currency is in VND.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $data = $this->validated();
        if (isset($data['salary']) && is_array($data['salary'])) {
            $data['salary']['currency'] ??= 'VND';
        }

        return $data;
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function employeeRules(bool $creating): array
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

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'employee_code' => ['description' => 'Code of the employee, unique among the live employees of the workspace: letters, digits, ".", "_" and "-", 1 to 50 characters, starting with a letter or digit.', 'example' => 'E-0001'],
            'full_name' => ['description' => 'Full name.', 'example' => 'Jane Doe'],
            'email' => ['description' => 'Work email, unique among the live employees of the workspace whatever its case.', 'example' => 'jane@example.test'],
            'phone' => ['description' => 'Work phone.', 'example' => '0901234567', 'required' => false],
            'joined_date' => ['description' => 'Date the employee joined, Y-m-d.', 'example' => '2025-03-01', 'required' => false],
            'department_id' => ['description' => 'A live department of the workspace (a UUID). null takes the employee out of any department.', 'example' => '0198a1c2-0000-7000-8000-000000000021', 'required' => false],
            'position_id' => ['description' => 'A live position of the workspace (a UUID). null takes the position away.', 'example' => '0198a1c2-0000-7000-8000-000000000030', 'required' => false],
            'salary' => ['description' => 'Confidential: needs `employee.salary.update`. `amount` is a whole number of the smallest unit of the currency (0 or more); `currency` is an ISO-4217 code in capitals and defaults to VND. null clears it.', 'example' => ['amount' => 15000000, 'currency' => 'VND'], 'required' => false],
            'contract' => ['description' => 'Confidential: needs `employee.contract.update`. `type` is 1 to 50 characters, `start_date` and `end_date` are Y-m-d (`end_date` may be null and may not be before `start_date`). null clears it.', 'example' => ['type' => 'PERMANENT', 'start_date' => '2025-03-01', 'end_date' => null], 'required' => false],
            'national_id' => ['description' => 'Confidential: needs `employee.personal_data.update`. A CMND (9 digits) or a CCCD (12 digits); spaces, dots and dashes are dropped. Unique among the live employees of the workspace. null clears it.', 'example' => '079201003456', 'required' => false],
            'date_of_birth' => ['description' => 'Confidential: needs `employee.personal_data.update`. Y-m-d, before today. null clears it.', 'example' => '1995-04-17', 'required' => false],
            'address' => ['description' => 'Confidential: needs `employee.personal_data.update`. At most 500 characters. null clears it.', 'example' => '12 Nguyen Hue, Ho Chi Minh City', 'required' => false],
            'bank_account' => ['description' => 'Confidential: needs `employee.personal_data.update`. 1 to 50 characters. null clears it.', 'example' => '9704221234567890', 'required' => false],
        ];
    }
}
