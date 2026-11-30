<?php

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Security\Hashing\BlindIndex;
use Illuminate\Database\QueryException;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P2-03, step 2: the confidential columns of employees are encrypted at rest, and the national id and the email
// are unique inside a workspace.

const CONFIDENTIAL_SAMPLE = [
    'salary' => ['amount' => 15000000, 'currency' => 'VND'],
    'contract' => ['type' => 'PERMANENT', 'start_date' => '2025-03-01', 'end_date' => null],
    'national_id' => '079201003456',
    'date_of_birth' => '1995-04-17',
    'address' => '12 Nguyen Hue, Ho Chi Minh City',
    'bank_account' => '9704221234567890',
];

/**
 * @param  array<string, mixed>  $attributes
 */
function createEmployee(string $tenant, array $attributes = []): Employee
{
    return TenantRun::as($tenant, fn () => Employee::factory()->create($attributes));
}

/**
 * The first line of a unique violation, or null when the statement went through.
 */
function uniqueViolation(Closure $statement): ?string
{
    try {
        $statement();
    } catch (QueryException $e) {
        return $e->getCode() === '23505' ? $e->getMessage() : throw $e;
    }

    return null;
}

it('stores every confidential column encrypted and reads it back through the model', function () {
    $tenant = Fx::tenant();
    $employee = createEmployee($tenant, CONFIDENTIAL_SAMPLE);

    $row = (array) Fx::db()->table('employees')->where('id', $employee->id)->first();
    $stored = TenantRun::as($tenant, fn () => Employee::query()->findOrFail($employee->id));

    foreach (array_keys(CONFIDENTIAL_SAMPLE) as $column) {
        expect($row[$column])->toStartWith('v1:');
    }

    $raw = implode(' ', array_map('strval', array_intersect_key($row, CONFIDENTIAL_SAMPLE)));
    foreach (['15000000', 'PERMANENT', '079201003456', '1995-04-17', 'Nguyen Hue', '9704221234567890'] as $plain) {
        expect($raw)->not->toContain($plain);
    }

    expect($stored->salary)->toBe(CONFIDENTIAL_SAMPLE['salary'])
        ->and($stored->contract)->toBe(CONFIDENTIAL_SAMPLE['contract'])
        ->and($stored->national_id)->toBe('079201003456')
        ->and($stored->bank_account)->toBe('9704221234567890');
})->group('db');

it('keeps the confidential columns empty when nothing was given', function () {
    $employee = createEmployee(Fx::tenant());

    $row = (array) Fx::db()->table('employees')->where('id', $employee->id)->first();

    expect(array_intersect_key($row, [...CONFIDENTIAL_SAMPLE, 'national_id_index' => 1]))->each->toBeNull();
})->group('db');

it('fills the blind index of the national id, and clears it with the id', function () {
    $tenant = Fx::tenant();
    $employee = createEmployee($tenant, ['national_id' => '079201003456']);
    $expected = app(BlindIndex::class)->compute('employees.national_id', $tenant, '079201003456');

    expect(Fx::db()->table('employees')->where('id', $employee->id)->value('national_id_index'))->toBe($expected);

    TenantRun::as($tenant, fn () => $employee->fresh()?->update(['national_id' => null]));

    expect(Fx::db()->table('employees')->where('id', $employee->id)->value('national_id_index'))->toBeNull();
})->group('db');

it('stores the national id in its normal form, so every way of writing it gives one index', function () {
    $tenant = Fx::tenant();
    $employee = createEmployee($tenant, ['national_id' => '079 201.003-456']);

    $row = (array) Fx::db()->table('employees')->where('id', $employee->id)->first();

    expect(TenantRun::as($tenant, fn () => Employee::query()->findOrFail($employee->id))->national_id)->toBe('079201003456')
        ->and($row['national_id_index'])->toBe(app(BlindIndex::class)->compute('employees.national_id', $tenant, '079201003456'));
})->group('db');

it('refuses a national id that is not 9 or 12 digits', function (string $raw) {
    createEmployee(Fx::tenant(), ['national_id' => $raw]);
})->group('db')->throws(InvalidArgumentException::class)->with(['letters' => ['07920100345A'], 'eleven digits' => ['07920100345']]);

it('gives the same national id another index in another workspace and lets both be created [RF4]', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();

    $first = createEmployee($a, ['national_id' => '079201003456']);
    $second = createEmployee($b, ['national_id' => '079201003456']);

    $indexes = Fx::db()->table('employees')->whereIn('id', [$first->id, $second->id])->pluck('national_id_index')->all();

    expect($indexes)->toHaveCount(2)
        ->and($indexes[0])->not->toBe($indexes[1]);
})->group('db');

it('refuses the same national id twice in one workspace, and frees it when the employee is deleted', function () {
    $tenant = Fx::tenant();
    $first = createEmployee($tenant, ['national_id' => '079201003456']);

    $message = uniqueViolation(fn () => createEmployee($tenant, ['national_id' => '079201003456']));
    expect($message)->toContain('uq_employees_national_id');

    TenantRun::as($tenant, fn () => $first->delete());

    expect(uniqueViolation(fn () => createEmployee($tenant, ['national_id' => '079201003456'])))->toBeNull();
})->group('db');

it('refuses the same email twice in one workspace whatever its case, but not across workspaces', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    createEmployee($a, ['email' => 'jane@example.test']);

    expect(uniqueViolation(fn () => createEmployee($a, ['email' => 'Jane@Example.TEST'])))->toContain('uq_employees_email')
        ->and(uniqueViolation(fn () => createEmployee($b, ['email' => 'jane@example.test'])))->toBeNull();
})->group('db');

it('refuses to write the national id without a workspace', function () {
    $employee = new Employee(['national_id' => '079201003456']);

    $employee->save();
})->group('db')->throws(InvalidArgumentException::class);
