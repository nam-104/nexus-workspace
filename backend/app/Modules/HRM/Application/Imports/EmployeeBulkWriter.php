<?php

namespace App\Modules\HRM\Application\Imports;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\MultiTenancy\TenantContext;
use App\Shared\Security\Hashing\BlindIndex;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Writes the employees of a checked file a chunk at a time, one INSERT for many rows. The rows are built through the model,
 * so the confidential columns are encrypted by the same casts as anywhere else, and the blind index of the ID number is
 * worked out as the model does when it saves; only the events of a single save (the id, the workspace, the index) are done
 * here by hand, because a chunk is not saved one by one. Runs inside the transaction of the import.
 */
final class EmployeeBulkWriter
{
    /** Every row of an INSERT has the same columns. */
    private const array COLUMNS = [
        'id', 'tenant_id', 'department_id', 'position_id', 'employee_code', 'full_name', 'email', 'phone', 'joined_date',
        'salary', 'contract', 'national_id', 'national_id_index', 'date_of_birth', 'address', 'bank_account', 'created_at', 'updated_at',
    ];

    public function __construct(
        private readonly TenantContext $context,
        private readonly BlindIndex $blind,
    ) {}

    /**
     * @param  list<array{row: int, attributes: array<string, mixed>}>  $rows
     * @return int how many employees were written
     */
    public function write(array $rows, int $chunk): int
    {
        $tenantId = $this->context->current() ?? throw new RuntimeException('Employees are imported inside a workspace.');
        $written = 0;

        foreach (array_chunk($rows, max(1, $chunk)) as $part) {
            $now = now();
            $insert = [];
            foreach ($part as $row) {
                $employee = new Employee($row['attributes']);
                if (isset($row['attributes']['national_id'])) {
                    $employee->setAttribute('national_id_index', $this->blind->compute('employees.national_id', $tenantId, (string) $row['attributes']['national_id']));
                }
                $employee->setAttribute('id', (string) Str::uuid7());
                $employee->setAttribute('tenant_id', $tenantId);
                $employee->setAttribute('created_at', $now);
                $employee->setAttribute('updated_at', $now);

                $attributes = $employee->getAttributes();
                $insert[] = array_merge(array_fill_keys(self::COLUMNS, null), array_intersect_key($attributes, array_flip(self::COLUMNS)));
            }

            // Not through the model: a chunk goes in with one statement, the scope of the workspace does not apply to an INSERT
            // and the row carries its own tenant_id, which row-level security checks.
            Employee::query()->getQuery()->insert($insert);
            $written += count($insert);
        }

        return $written;
    }
}
