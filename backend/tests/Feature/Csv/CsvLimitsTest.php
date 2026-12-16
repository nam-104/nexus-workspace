<?php

use App\Shared\Support\Csv\CsvLimits;

// Task P2-08, step 8.1: the limits of a file are the ones of the configuration (10 MB and 10,000 rows unless the environment
// says otherwise), so a workspace can be refused a bigger one and an operator can allow more without a deploy of code.

it('has the limits of the plan unless the environment says otherwise: 10 MB, 10,000 rows, 500 errors in a report', function () {
    expect(config('imports.max_bytes'))->toBe(10 * 1024 * 1024)
        ->and(config('imports.max_rows'))->toBe(10000)
        ->and(config('imports.max_errors'))->toBe(500)
        ->and(config('imports.export_max_rows'))->toBe(10000);
});

it('reads its limits from the configuration', function () {
    config(['imports.max_bytes' => 1234, 'imports.max_rows' => 56]);

    $limits = CsvLimits::fromConfig();

    expect($limits->maxBytes)->toBe(1234)->and($limits->maxRows)->toBe(56);
});
