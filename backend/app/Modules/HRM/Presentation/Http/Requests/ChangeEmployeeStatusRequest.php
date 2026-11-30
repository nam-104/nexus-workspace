<?php

namespace App\Modules\HRM\Presentation\Http\Requests;

use App\Modules\HRM\Application\Employees\EmployeeAccess;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;

class ChangeEmployeeStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');
        if (! $employee instanceof Employee) {
            return false;
        }

        app(EmployeeAccess::class)->assertInScope($this, 'employee.update', $employee);

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', 'in:ACTIVE,LEAVE,TERMINATED'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'status' => ['description' => 'The new status: ACTIVE, LEAVE or TERMINATED. Ending the employment this way does not touch the person\'s account (offboarding, P2-07).', 'example' => 'LEAVE'],
            'reason' => ['description' => 'Why, kept in the audit log. At most 500 characters.', 'example' => 'Maternity leave', 'required' => false],
        ];
    }
}
