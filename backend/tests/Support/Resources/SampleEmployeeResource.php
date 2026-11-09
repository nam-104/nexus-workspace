<?php

namespace Tests\Support\Resources;

use App\Shared\Http\Resources\GuardedResource;
use Illuminate\Http\Request;

/**
 * Stand-in for the employee resource of Phase 2 (module HRM): one plain field per kind of sensitive data, from an
 * array record.
 *
 * @property array<string, mixed> $resource
 */
final class SampleEmployeeResource extends GuardedResource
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
            'id' => $this->resource['id'],
            'full_name' => $this->resource['full_name'],
            'salary' => $this->resource['salary'],
            'contract_number' => $this->resource['contract_number'],
            'national_id' => $this->resource['national_id'],
        ];
    }
}
