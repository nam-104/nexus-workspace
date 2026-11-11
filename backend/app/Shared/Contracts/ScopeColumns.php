<?php

namespace App\Shared\Contracts;

use InvalidArgumentException;

/**
 * Where a table keeps the two things a data scope looks at, so DataScopeFilter can narrow a query on it.
 *
 * - $employee: the column that holds the employee a row belongs to (employees.id for employees), or null when rows of
 *   the table do not belong to an employee. Then OWN means "the department I am in" instead of "my own row".
 * - $department: the column that holds the department of the row (employees.department_id, departments.id), or null
 *   when rows have none; such a table cannot be narrowed by DEPARTMENT.
 *
 * Columns are written as "table.column" or "column".
 */
final readonly class ScopeColumns
{
    public function __construct(public ?string $employee, public ?string $department)
    {
        if ($employee === null && $department === null) {
            throw new InvalidArgumentException('A table that has neither an employee nor a department column cannot be narrowed by a data scope.');
        }
    }

    public static function employees(): self
    {
        return new self('employees.id', 'employees.department_id');
    }

    public static function departments(): self
    {
        return new self(null, 'departments.id');
    }
}
