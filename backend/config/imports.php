<?php

// Limits of the CSV import and export of employees (P2-08). Read through App\Shared\Support\Csv\CsvLimits.
return [
    // The largest file an import accepts, in bytes (10 MB), and the most data rows in it (the header is not counted).
    'max_bytes' => (int) env('IMPORT_MAX_BYTES', 10 * 1024 * 1024),
    'max_rows' => (int) env('IMPORT_MAX_ROWS', 10000),

    // An import that has been waiting or running for longer than this many minutes is taken to have been lost (a worker
    // that was killed) and is ended, so the workspace can import again.
    'stale_after_minutes' => (int) env('IMPORT_STALE_AFTER_MINUTES', 30),

    // How many row errors an import report keeps (the count of all of them is kept apart), and how many rows are checked
    // and written at a time.
    'max_errors' => 500,
    'chunk' => 500,

    // The most employees one export returns; more is refused so the filters get narrower.
    'export_max_rows' => (int) env('EXPORT_MAX_ROWS', 10000),
];
