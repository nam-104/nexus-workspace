<?php

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Security\Encryption\EncryptedAttribute;

// Task P2-03, step 2: every confidential column of employees is cast through EncryptedAttribute, with its own purpose,
// and is documented in the SQL reference (docs/database/schema_core_identity.sql).

it('casts every confidential column of Employee through EncryptedAttribute with its own purpose', function () {
    $casts = (new Employee)->getCasts();
    $problems = [];

    foreach (Employee::CONFIDENTIAL as $column => $format) {
        $expected = EncryptedAttribute::class.':employees.'.$column.($format === 'json' ? ',json' : '');
        if (($casts[$column] ?? null) !== $expected) {
            $problems[] = "{$column} is not cast as [{$expected}]";
        }
    }

    expect($problems)->toBe([])
        ->and(array_keys(Employee::CONFIDENTIAL))->toBe(['salary', 'contract', 'national_id', 'date_of_birth', 'address', 'bank_account']);
})->group('arch', 'sec');

it('documents the confidential columns and the blind index in the SQL reference', function () {
    $sql = (string) file_get_contents(base_path('../docs/database/schema_core_identity.sql'));
    preg_match('/CREATE TABLE employees \((.*?)\n\);/s', $sql, $match);

    $missing = array_filter([...array_keys(Employee::CONFIDENTIAL), 'national_id_index'], fn (string $column): bool => ! str_contains($match[1] ?? '', $column.' '));

    expect($match)->not->toBeEmpty()
        ->and(array_values($missing))->toBe([]);
})->group('arch', 'sec');

it('never lets a mass assignment write the blind index', function () {
    expect((new Employee)->isFillable('national_id_index'))->toBeFalse()
        ->and((new Employee)->isFillable('national_id'))->toBeTrue()
        ->and((new Employee)->isFillable('position_id'))->toBeTrue();
})->group('arch', 'sec');
