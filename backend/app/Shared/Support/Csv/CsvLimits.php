<?php

namespace App\Shared\Support\Csv;

/**
 * How big a CSV file may be: bytes and data rows (the header is not one of them).
 */
final readonly class CsvLimits
{
    public function __construct(
        public int $maxBytes,
        public int $maxRows,
    ) {}

    /** The limits of config/imports.php (IMPORT_MAX_BYTES, IMPORT_MAX_ROWS). */
    public static function fromConfig(): self
    {
        return new self((int) config('imports.max_bytes'), (int) config('imports.max_rows'));
    }
}
