<?php

use App\Modules\HRM\Application\Employees\ManageEmployees;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Exceptions\BusinessException;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P2-03, step 4: the use cases that write employees, called inside a workspace as a request does (the HTTP layer is
// step 5). Every refusal is a BusinessException; a call that changes nothing writes and audits nothing.

const MANAGE_FULL = [
    'employee_code' => 'E-100',
    'full_name' => 'Jane Doe',
    'email' => 'jane@example.test',
    'phone' => '0901234567',
    'joined_date' => '2025-03-01',
    'salary' => ['amount' => 15000000, 'currency' => 'VND'],
    'contract' => ['type' => 'PERMANENT', 'start_date' => '2025-03-01', 'end_date' => null],
    'national_id' => '079201003456',
    'date_of_birth' => '1995-04-17',
    'address' => '12 Nguyen Hue, Ho Chi Minh City',
    'bank_account' => '9704221234567890',
];

/**
 * @template T
 *
 * @param  Closure(ManageEmployees): T  $use
 * @return T
 */
function managing(string $tenant, Closure $use): mixed
{
    return TenantRun::as($tenant, fn () => $use(app(ManageEmployees::class)));
}

/**
 * @param  array<string, mixed>  $data
 */
function hire(string $tenant, array $data = []): Employee
{
    return managing($tenant, fn (ManageEmployees $m) => $m->create([...MANAGE_FULL, ...$data]));
}

/**
 * The audit entries of one action in the workspace, as arrays with decoded old and new values.
 *
 * @return array<int, array<string, mixed>>
 */
function auditOf(string $tenant, string $action): array
{
    return Fx::db()->table('audit_logs')->where('tenant_id', $tenant)->where('action', $action)->orderBy('id')->get()
        ->map(fn ($row): array => [...(array) $row, 'old_values' => json_decode((string) $row->old_values, true), 'new_values' => json_decode((string) $row->new_values, true)])
        ->values()
        ->all();
}

/**
 * The needles that are found in the text: a test that expects none finds out which one leaked.
 *
 * @param  list<string>  $needles
 * @return list<string>
 */
function foundIn(string $text, array $needles): array
{
    return array_values(array_filter($needles, fn (string $needle): bool => str_contains($text, $needle)));
}

function refusalCode(Closure $callback): ?string
{
    try {
        $callback();
    } catch (BusinessException $e) {
        return $e->errorCode.':'.$e->status;
    }

    return null;
}

it('creates an employee with every field and keeps the confidential ones encrypted', function () {
    $tenant = Fx::tenant();
    $department = Fx::department($tenant, 'ENG');
    $position = Fx::position($tenant, 'DEV');

    $employee = hire($tenant, ['department_id' => $department, 'position_id' => $position]);

    $row = (array) Fx::db()->table('employees')->where('id', $employee->id)->first();
    expect($row['employee_code'])->toBe('E-100')
        ->and($row['department_id'])->toBe($department)
        ->and($row['position_id'])->toBe($position)
        ->and($row['status'])->toBe('ACTIVE')
        ->and($row['salary'])->toStartWith('v1:')
        ->and($row['national_id_index'])->toStartWith('v1:')
        ->and($employee->salary)->toBe(['amount' => 15000000, 'currency' => 'VND']);
})->group('auth', 'tenant');

it('audits a creation without a single confidential value', function () {
    $tenant = Fx::tenant();
    $employee = hire($tenant);

    $entries = auditOf($tenant, 'employee.created');

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['resource_type'])->toBe('employee')
        ->and($entries[0]['resource_id'])->toBe($employee->id)
        ->and($entries[0]['new_values'])->toMatchArray(['employee_code' => 'E-100', 'full_name' => 'Jane Doe', 'salary' => '[redacted]', 'national_id' => '[redacted]', 'address' => '[redacted]'])
        ->and(foundIn((string) json_encode($entries[0]), ['15000000', '079201003456', 'Nguyen Hue', '9704221234567890', 'PERMANENT']))->toBe([]);
})->group('auth', 'tenant');

it('refuses a department or a position that is deleted, of another workspace or not there', function (string $field, string $table, string $expected) {
    $tenant = Fx::tenant();
    $deleted = $table === 'departments' ? Fx::department($tenant, 'OLD') : Fx::position($tenant, 'OLD');
    Fx::db()->table($table)->where('id', $deleted)->update(['deleted_at' => now()]);
    $theirs = $table === 'departments' ? Fx::department(Fx::tenant(), 'THEIRS') : Fx::position(Fx::tenant(), 'THEIRS');

    foreach ([$deleted, $theirs, '0198a1c2-0000-7000-8000-0000000000ff'] as $id) {
        expect(refusalCode(fn () => hire($tenant, [$field => $id])))->toBe($expected);
    }
    expect(Fx::db()->table('employees')->where('tenant_id', $tenant)->count())->toBe(0);
})->group('auth', 'tenant')->with([
    'department' => ['department_id', 'departments', 'department_not_found:422'],
    'position' => ['position_id', 'positions', 'position_not_found:422'],
]);

it('refuses a code, an email in any case and a national id in any form that are taken [RF2]', function () {
    $tenant = Fx::tenant();
    hire($tenant);

    expect(refusalCode(fn () => hire($tenant, ['email' => 'other@example.test', 'national_id' => '111111111'])))->toBe('employee_code_taken:409')
        ->and(refusalCode(fn () => hire($tenant, ['employee_code' => 'E-101', 'email' => 'Jane@Example.TEST', 'national_id' => '111111111'])))->toBe('employee_email_taken:409')
        ->and(refusalCode(fn () => hire($tenant, ['employee_code' => 'E-101', 'email' => 'other@example.test', 'national_id' => '079 201.003-456'])))->toBe('national_id_taken:409')
        ->and(Fx::db()->table('employees')->where('tenant_id', $tenant)->count())->toBe(1);
})->group('auth', 'tenant');

it('does not say who has the national id that is taken', function () {
    $tenant = Fx::tenant();
    hire($tenant);

    try {
        hire($tenant, ['employee_code' => 'E-101', 'email' => 'other@example.test']);
        $message = '';
    } catch (BusinessException $e) {
        $message = $e->getMessage();
    }

    expect($message)->not->toBe('')
        ->and(foundIn($message, ['E-100', 'Jane', '079201003456']))->toBe([]);
})->group('auth', 'tenant');

it('writes and audits nothing when an update changes nothing, and does not touch what is left out', function () {
    $tenant = Fx::tenant();
    $employee = hire($tenant);

    managing($tenant, fn (ManageEmployees $m) => $m->update($employee->fresh() ?? $employee, []));
    managing($tenant, fn (ManageEmployees $m) => $m->update(Employee::query()->findOrFail($employee->id), [
        'full_name' => 'Jane Doe', 'email' => 'JANE@example.test', 'national_id' => '079 201.003-456', 'salary' => ['amount' => 15000000, 'currency' => 'VND'],
    ]));

    expect(auditOf($tenant, 'employee.updated'))->toBe([])
        ->and(Fx::db()->table('employees')->where('id', $employee->id)->value('updated_at'))->toEqual(Fx::db()->table('employees')->where('id', $employee->id)->value('created_at'));
})->group('auth', 'tenant');

it('audits what changed with old and new values for the plain fields and a redaction for the confidential ones', function () {
    $tenant = Fx::tenant();
    $employee = hire($tenant);

    managing($tenant, fn (ManageEmployees $m) => $m->update(Employee::query()->findOrFail($employee->id), [
        'full_name' => 'Jane Smith', 'salary' => ['amount' => 20000000, 'currency' => 'VND'], 'address' => null,
    ]));

    $entry = auditOf($tenant, 'employee.updated')[0];

    // The audit log keeps JSONB, which does not keep the order of the keys.
    expect($entry['old_values'])->toEqualCanonicalizing(['full_name' => 'Jane Doe', 'salary' => '[redacted]', 'address' => '[redacted]'])
        ->and($entry['new_values'])->toEqualCanonicalizing(['full_name' => 'Jane Smith', 'salary' => '[redacted]', 'address' => '[redacted]'])
        ->and(foundIn((string) json_encode($entry), ['20000000', 'Nguyen Hue']))->toBe([]);

    $row = (array) Fx::db()->table('employees')->where('id', $employee->id)->first();
    expect($row['address'])->toBeNull()
        ->and(TenantRun::as($tenant, fn () => Employee::query()->findOrFail($employee->id))->salary)->toBe(['amount' => 20000000, 'currency' => 'VND']);
})->group('auth', 'tenant');

it('moves an employee to a live department and refuses one that is deleted', function () {
    $tenant = Fx::tenant();
    $first = Fx::department($tenant, 'A');
    $second = Fx::department($tenant, 'B');
    $gone = Fx::department($tenant, 'C');
    Fx::db()->table('departments')->where('id', $gone)->update(['deleted_at' => now()]);
    $employee = hire($tenant, ['department_id' => $first]);
    $update = fn (string $department) => managing($tenant, fn (ManageEmployees $m) => $m->update(Employee::query()->findOrFail($employee->id), ['department_id' => $department]));

    expect(refusalCode(fn () => $update($gone)))->toBe('department_not_found:422')
        ->and(Fx::db()->table('employees')->where('id', $employee->id)->value('department_id'))->toBe($first);

    $update($second);

    expect(Fx::db()->table('employees')->where('id', $employee->id)->value('department_id'))->toBe($second);
})->group('auth', 'tenant');

it('lets an employee keep a department that was deleted after they were given it, while other things change', function () {
    $tenant = Fx::tenant();
    $department = Fx::department($tenant, 'A');
    $employee = hire($tenant, ['department_id' => $department]);
    Fx::db()->table('departments')->where('id', $department)->update(['deleted_at' => now()]);

    managing($tenant, fn (ManageEmployees $m) => $m->update(Employee::query()->findOrFail($employee->id), ['full_name' => 'Jane Smith', 'department_id' => $department]));

    expect(Fx::db()->table('employees')->where('id', $employee->id)->value('full_name'))->toBe('Jane Smith');
})->group('auth', 'tenant');

it('refuses an email or code of another live employee on update', function () {
    $tenant = Fx::tenant();
    hire($tenant);
    $other = hire($tenant, ['employee_code' => 'E-200', 'email' => 'other@example.test', 'national_id' => '111111111']);
    $update = fn (array $data) => managing($tenant, fn (ManageEmployees $m) => $m->update(Employee::query()->findOrFail($other->id), $data));

    expect(refusalCode(fn () => $update(['email' => 'JANE@example.test'])))->toBe('employee_email_taken:409')
        ->and(refusalCode(fn () => $update(['employee_code' => 'E-100'])))->toBe('employee_code_taken:409')
        ->and(refusalCode(fn () => $update(['national_id' => '079201003456'])))->toBe('national_id_taken:409');
})->group('auth', 'tenant');

it('changes the status, audits it with the reason, and does nothing for the same status', function () {
    $tenant = Fx::tenant();
    $employee = hire($tenant);
    $change = fn (string $status, ?string $reason = null) => managing($tenant, fn (ManageEmployees $m) => $m->changeStatus(Employee::query()->findOrFail($employee->id), $status, $reason));

    $change('ACTIVE');
    $change('LEAVE', 'Maternity leave');

    $entries = auditOf($tenant, 'employee.status_changed');
    expect(Fx::db()->table('employees')->where('id', $employee->id)->value('status'))->toBe('LEAVE')
        ->and($entries)->toHaveCount(1)
        ->and($entries[0]['old_values'])->toBe(['status' => 'ACTIVE'])
        ->and($entries[0]['new_values'])->toEqualCanonicalizing(['status' => 'LEAVE', 'reason' => 'Maternity leave']);
})->group('auth', 'tenant');

it('deletes an employee nobody is linked to, audits it, and frees the code and the national id', function () {
    $tenant = Fx::tenant();
    $employee = hire($tenant);

    managing($tenant, fn (ManageEmployees $m) => $m->delete(Employee::query()->findOrFail($employee->id)));

    expect(Fx::db()->table('employees')->where('id', $employee->id)->value('deleted_at'))->not->toBeNull()
        ->and(auditOf($tenant, 'employee.deleted'))->toHaveCount(1)
        ->and(foundIn((string) json_encode(auditOf($tenant, 'employee.deleted')), ['079201003456']))->toBe([]);

    expect(hire($tenant)->id)->not->toBe($employee->id);
})->group('auth', 'tenant');

it('refuses to delete an employee a member is linked to', function () {
    $tenant = Fx::tenant();
    $employee = hire($tenant);
    Fx::membership($tenant, Fx::user(), 'ACTIVE', $employee->id);

    expect(refusalCode(fn () => managing($tenant, fn (ManageEmployees $m) => $m->delete(Employee::query()->findOrFail($employee->id)))))->toBe('employee_linked_to_member:409')
        ->and(Fx::db()->table('employees')->where('id', $employee->id)->value('deleted_at'))->toBeNull();
})->group('auth', 'tenant');
