<?php

namespace App\Modules\HRM\Application\Imports;

use RuntimeException;

/**
 * Between the check of a file and its write, a department or a position that rows use was deleted. Thrown inside the
 * transaction of the write so that nothing of it is kept.
 */
final class ImportRowsChanged extends RuntimeException
{
    /**
     * @param  list<array{row: int, column: string|null, code: string}>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The departments or positions of the rows changed while the import was written.');
    }
}
