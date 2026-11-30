<?php

namespace App\Modules\HRM\Presentation\Http\Requests;

use App\Modules\HRM\Application\Employees\EmployeeAccess;
use App\Modules\HRM\Application\Employees\EmployeeFieldGuard;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;

class UpdateEmployeeRequest extends EmployeeWriteRequest
{
    /**
     * The employee has to lie in the scope of employee.update, then the confidential fields of the body are checked
     * against the employee as they are and as they would be after a move; both before the data.
     */
    public function authorize(): bool
    {
        $employee = $this->route('employee');
        if (! $employee instanceof Employee) {
            return false;
        }

        app(EmployeeAccess::class)->assertInScope($this, 'employee.update', $employee);
        app(EmployeeFieldGuard::class)->assertMayWrite($this, $this->sentBody(), $employee);

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return $this->employeeRules(creating: false);
    }
}
