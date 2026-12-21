<?php

// Task P2-03, step 5: an action of EmployeeController that returns an employee shows confidential fields, so it has to
// write the read entry (ConfidentialReadAudit::flush) before it returns. A new action that forgets turns this red.

it('writes the read audit entry in every action of EmployeeController that renders an EmployeeResource', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/app/Modules/HRM/Presentation/Http/Controllers/EmployeeController.php');
    $actions = explode("\n    public function ", $source);
    array_shift($actions);

    $withoutFlush = [];
    $rendering = 0;
    foreach ($actions as $action) {
        $name = strstr($action, '(', true);
        if (str_contains($action, 'EmployeeResource')) {
            $rendering++;
            if (! str_contains($action, '->flush(')) {
                $withoutFlush[] = $name;
            }
        }
    }

    expect($rendering)->toBeGreaterThanOrEqual(5)
        ->and($withoutFlush)->toBe([]);
})->group('arch', 'sec');
