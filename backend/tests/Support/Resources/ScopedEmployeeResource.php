<?php

namespace Tests\Support\Resources;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Http\Resources\GuardedResource;
use Illuminate\Http\Request;

/**
 * Stand-in for the employee resource of Phase 2 on a real employee row (a ScopedRecord): the table has no salary,
 * contract or personal data yet, so those fields carry fixed values; what the tests look at is which rows show them.
 *
 * @property Employee $resource
 */
final class ScopedEmployeeResource extends GuardedResource
{
    protected function guardedFields(): array
    {
        return [
            'salary' => 'employee.salary.view',
            'contract_number' => 'employee.contract.view',
            'national_id' => 'employee.personal_data.view',
        ];
    }

    protected function fields(Request $request): array
    {
        return [
            'employee_code' => $this->resource->employee_code,
            'salary' => 25_000_000,
            'contract_number' => 'HD-'.$this->resource->employee_code,
            'national_id' => '0790'.$this->resource->employee_code,
        ];
    }
}
