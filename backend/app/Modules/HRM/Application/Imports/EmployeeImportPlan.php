<?php

namespace App\Modules\HRM\Application\Imports;

/**
 * What checking a whole file came to: the rows that can be written (as the fields of an employee, ready to be saved) and
 * the errors. An error says the row, the column and what is wrong; it never carries the value of a cell, which may be
 * confidential. Only the first $maxErrors are kept, in the order of the file, and errorCount says how many there were.
 */
final readonly class EmployeeImportPlan
{
    /**
     * @param  list<array{row: int, attributes: array<string, mixed>}>  $rows
     * @param  list<array{row: int, column: string|null, code: string}>  $errors
     * @param  list<string>  $sensitiveGroups  the confidential groups that the file has values in
     */
    public function __construct(
        public int $totalRows,
        public array $rows,
        public array $errors,
        public int $errorCount,
        public array $sensitiveGroups,
    ) {}

    public function valid(): bool
    {
        return $this->errorCount === 0;
    }
}
