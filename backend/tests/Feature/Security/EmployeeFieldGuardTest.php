<?php

use App\Modules\HRM\Application\Employees\EmployeeFieldGuard;
use App\Modules\HRM\Application\Employees\SensitiveGroup;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\SensitiveDataAccess;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Http\Request;

// Task P2-03, step 4: a body that names a sensitive field is refused with 403 when the caller may not write it, by the
// presence of the key and not by its value, and the permission has to reach the record before and after a move.

/**
 * A guard whose caller holds the given permissions; $reaches decides per record (permission, record) when it is given,
 * and $onAsk hears every question (permission, department of the record).
 *
 * @param  list<string>  $held
 * @param  Closure(string, Employee): bool|null  $reaches
 * @param  Closure(string, ?string): void|null  $onAsk
 */
function guardFor(array $held, ?Closure $reaches = null, ?Closure $onAsk = null): EmployeeFieldGuard
{
    $access = new class($held, $reaches, $onAsk) implements SensitiveDataAccess
    {
        /**
         * @param  list<string>  $held
         */
        public function __construct(private readonly array $held, private readonly ?Closure $reaches, private readonly ?Closure $onAsk) {}

        public function allows(Request $request, string $permission, mixed $record): bool
        {
            if ($this->onAsk !== null) {
                ($this->onAsk)($permission, $record->department_id);
            }

            return in_array($permission, $this->held, true) && ($this->reaches === null || ($this->reaches)($permission, $record));
        }
    };

    return new EmployeeFieldGuard($access);
}

/**
 * @param  array<string, mixed>  $body
 */
function jsonRequest(array $body): Request
{
    return Request::create('/api/v1/employees', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
}

/**
 * The refusal the guard gives for a body, or a failure of the test when it gives none.
 *
 * @param  array<string, mixed>  $body
 */
function refusalOf(EmployeeFieldGuard $guard, array $body, Employee $target): BusinessException
{
    try {
        $guard->assertMayWrite(jsonRequest($body), $body, $target);
    } catch (BusinessException $e) {
        return $e;
    }

    throw new RuntimeException('The guard let the body through.');
}

it('lets a body without any sensitive field through and asks nothing', function () {
    $asked = [];
    $body = ['full_name' => 'Jane', 'email' => 'jane@example.test'];

    guardFor([], null, function (string $permission) use (&$asked): void {
        $asked[] = $permission;
    })->assertMayWrite(jsonRequest($body), $body, new Employee);

    expect($asked)->toBe([]);
})->group('sec');

it('refuses a sensitive key whatever its value, by presence [RF1]', function (mixed $value) {
    $refusal = refusalOf(guardFor([]), ['salary' => $value], new Employee);

    expect($refusal->status)->toBe(403)
        ->and($refusal->errorCode)->toBe('forbidden')
        ->and($refusal->details)->toBe(['fields' => ['salary']]);
})->group('sec')->with(['null' => [null], 'empty string' => [''], 'text' => ['abc'], 'zero' => [0], 'empty array' => [[]], 'object' => [['amount' => 1, 'currency' => 'VND']]]);

it('names every refused field, in the order of the body, and only those', function () {
    $body = ['full_name' => 'Jane', 'address' => 'x', 'salary' => ['amount' => 1, 'currency' => 'VND'], 'contract' => null, 'national_id' => '079201003456'];

    expect(refusalOf(guardFor(['employee.contract.update']), $body, new Employee)->details)->toBe(['fields' => ['address', 'salary', 'national_id']]);
})->group('sec');

it('lets the write through when every named group is held', function () {
    $body = ['salary' => ['amount' => 1, 'currency' => 'VND'], 'contract' => null, 'bank_account' => '1234'];

    guardFor(['employee.salary.update', 'employee.contract.update', 'employee.personal_data.update'])->assertMayWrite(jsonRequest($body), $body, new Employee);
})->group('sec')->throwsNoExceptions();

it('maps each sensitive field to one group, and each group to its permissions', function () {
    expect(SensitiveGroup::forField('salary'))->toBe(SensitiveGroup::Salary)
        ->and(SensitiveGroup::forField('contract'))->toBe(SensitiveGroup::Contract)
        ->and(array_map(fn (string $f) => SensitiveGroup::forField($f), ['national_id', 'date_of_birth', 'address', 'bank_account']))->each->toBe(SensitiveGroup::PersonalData)
        ->and(SensitiveGroup::forField('full_name'))->toBeNull()
        ->and(SensitiveGroup::PersonalData->viewPermission())->toBe('employee.personal_data.view')
        ->and(SensitiveGroup::PersonalData->updatePermission())->toBe('employee.personal_data.update')
        ->and(SensitiveGroup::allFields())->toEqualCanonicalizing(array_keys(Employee::CONFIDENTIAL));
})->group('sec');

it('needs the permission to reach the record before the move and after it', function (string $reachable) {
    $current = new Employee(['department_id' => 'D-OLD']);
    $body = ['department_id' => 'D-NEW', 'salary' => ['amount' => 1, 'currency' => 'VND']];
    $reaches = fn (string $permission, Employee $record): bool => $record->department_id === $reachable;

    $refusal = refusalOf(guardFor(['employee.salary.update'], $reaches), $body, $current);

    expect($refusal->details)->toBe(['fields' => ['salary']])
        // The guard asked about a copy: the employee being changed is not moved by it.
        ->and($current->department_id)->toBe('D-OLD');
})->group('sec')->with(['only the old department' => ['D-OLD'], 'only the new department' => ['D-NEW']]);

it('lets a move through when the permission reaches both departments', function () {
    $current = new Employee(['department_id' => 'D-OLD']);
    $body = ['department_id' => 'D-NEW', 'salary' => null];

    guardFor(['employee.salary.update'])->assertMayWrite(jsonRequest($body), $body, $current);
})->group('sec')->throwsNoExceptions();

it('asks about the current record only when the department is not in the body', function () {
    $asked = [];
    $body = ['salary' => null];

    guardFor(['employee.salary.update'], null, function (string $permission, ?string $department) use (&$asked): void {
        $asked[] = [$permission, $department];
    })->assertMayWrite(jsonRequest($body), $body, new Employee(['department_id' => 'D-OLD']));

    expect($asked)->toBe([['employee.salary.update', 'D-OLD']]);
})->group('sec');

it('takes a department of the body that is not a text as no department, which a narrow scope does not reach', function () {
    $body = ['department_id' => ['x'], 'salary' => null];
    $reaches = fn (string $permission, Employee $record): bool => $record->department_id !== null;

    expect(refusalOf(guardFor(['employee.salary.update'], $reaches), $body, new Employee(['department_id' => 'D-OLD']))->status)->toBe(403);
})->group('sec');

it('ignores a department that is sent without any sensitive field', function () {
    $asked = [];
    $body = ['department_id' => 'D-NEW', 'full_name' => 'Jane'];

    guardFor([], null, function (string $permission) use (&$asked): void {
        $asked[] = $permission;
    })->assertMayWrite(jsonRequest($body), $body, new Employee(['department_id' => 'D-OLD']));

    expect($asked)->toBe([]);
})->group('sec');
