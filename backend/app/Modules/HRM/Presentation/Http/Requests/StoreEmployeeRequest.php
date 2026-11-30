<?php

namespace App\Modules\HRM\Presentation\Http\Requests;

use App\Modules\HRM\Application\Employees\EmployeeAccess;
use App\Modules\HRM\Application\Employees\EmployeeFieldGuard;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;

class StoreEmployeeRequest extends EmployeeWriteRequest
{
    /**
     * The department of the new employee has to lie in the scope of employee.create (nobody with a narrow scope creates
     * an employee outside it, or in none), then the confidential fields of the body are checked; both before the data.
     */
    public function authorize(): bool
    {
        $body = $this->sentBody();
        $department = is_string($body['department_id'] ?? null) ? $body['department_id'] : null;
        $target = new Employee(['department_id' => $department]);

        app(EmployeeAccess::class)->assertInScope($this, 'employee.create', $target);
        app(EmployeeFieldGuard::class)->assertMayWrite($this, $body, $target);

        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return $this->employeeRules(creating: true);
    }
}
