<?php

namespace App\Shared\Support\Csv;

/**
 * A CSV file that was read: its header, and its data rows keyed by the number the row has in the file (the header is row 1,
 * the first data row is 2, a blank line counts as a row). A row has as many cells as the file gave it, which is not
 * always as many as the header has: whoever uses the rows has to look.
 */
final readonly class CsvDocument
{
    /**
     * @param  list<string>  $headers  trimmed and in lower case
     * @param  array<int, list<string>>  $rows
     */
    public function __construct(
        public array $headers,
        public array $rows,
    ) {}
}
