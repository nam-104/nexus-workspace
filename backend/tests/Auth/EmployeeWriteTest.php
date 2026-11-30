<?php

use Tests\Support\Employees;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P2-03, step 5: the write endpoints of employees through the HTTP API, as a person with a phone token. The order
// of the checks is the one of docs/plan/p2-03-employees-ke-hoach.md, 4.4: route permission 403, employee 404, scope 403,
// confidential fields 403 (by the presence of the key), data 422, department and position 422/403, conflicts 409.

it('creates an employee, shows the confidential fields to someone who may see them, and keeps them encrypted', function () {
    [$tenant, $token] = Employees::person();

    $response = Employees::call($token, $tenant, 'POST', Employees::URI, Employees::BODY)->assertCreated();
    $row = (array) Fx::db()->table('employees')->where('id', $response->json('data.id'))->first();

    expect(array_keys($response->json('data')))->toBe(['id', 'employee_code', 'full_name', 'email', 'phone', 'status', 'department_id', 'position_id', 'joined_date', 'salary', 'contract', 'national_id', 'date_of_birth', 'address', 'bank_account', 'created_at'])
        ->and($response->json('data.salary'))->toBe(['amount' => 15000000, 'currency' => 'VND'])
        ->and($response->json('data.national_id'))->toBe('079201003456')
        ->and($response->json('data.status'))->toBe('ACTIVE')
        ->and($row['tenant_id'])->toBe($tenant)
        ->and($row['salary'])->toStartWith('v1:')
        ->and($row['address'])->toStartWith('v1:');
})->group('auth', 'tenant');

it('creates with only the required fields, and defaults the currency of a salary to VND', function () {
    [$tenant, $token] = Employees::person();

    $minimal = Employees::call($token, $tenant, 'POST', Employees::URI, ['employee_code' => 'E-1', 'full_name' => 'Min', 'email' => 'min@example.test'])->assertCreated();
    $noCurrency = Employees::call($token, $tenant, 'POST', Employees::URI, ['employee_code' => 'E-2', 'full_name' => 'Sal', 'email' => 'sal@example.test', 'salary' => ['amount' => 100]])->assertCreated();

    expect($minimal->json('data.salary'))->toBeNull()
        ->and($noCurrency->json('data.salary'))->toBe(['amount' => 100, 'currency' => 'VND']);
})->group('auth', 'tenant');

it('writes a confidential field for a caller who may write it but not read it, and does not show it back', function () {
    [$tenant, $token] = Employees::person(['employee.view' => 'TENANT', 'employee.create' => 'TENANT', 'employee.salary.update' => 'TENANT']);

    $response = Employees::call($token, $tenant, 'POST', Employees::URI, ['employee_code' => 'E-1', 'full_name' => 'Jane', 'email' => 'jane@example.test', 'salary' => ['amount' => 1, 'currency' => 'VND']])->assertCreated();

    expect(array_key_exists('salary', $response->json('data')))->toBeFalse()
        ->and(Fx::db()->table('employees')->where('id', $response->json('data.id'))->value('salary'))->toStartWith('v1:');
})->group('auth', 'tenant');

it('refuses the whole request when it names a confidential field the caller may not write, whatever the value [RF1]', function (array $body) {
    [$tenant, $token] = Employees::person();
    $id = Employees::create($token, $tenant);
    [, $limited] = Employees::person(['employee.view' => 'TENANT', 'employee.update' => 'TENANT', 'employee.contract.update' => 'TENANT'], $tenant);

    $before = (array) Fx::db()->table('employees')->where('id', $id)->first();
    $response = Employees::call($limited, $tenant, 'PATCH', Employees::URI.'/'.$id, ['full_name' => 'Changed', ...$body]);

    $response->assertForbidden()->assertJsonPath('error.code', 'forbidden')->assertJsonPath('error.details.fields', array_keys($body));
    expect((array) Fx::db()->table('employees')->where('id', $id)->first())->toBe($before);
})->group('auth', 'tenant', 'sec')->with([
    'salary null' => [['salary' => null]],
    'salary text' => [['salary' => 'abc']],
    'salary object' => [['salary' => ['amount' => 1, 'currency' => 'VND']]],
    'address empty' => [['address' => '']],
    'two fields' => [['bank_account' => null, 'national_id' => '079201003456']],
]);

it('answers 403 before 422 when a refused field comes with invalid data', function () {
    [$tenant, $token] = Employees::person(['employee.create' => 'TENANT']);

    Employees::call($token, $tenant, 'POST', Employees::URI, ['full_name' => '', 'email' => 'not an email', 'salary' => 'abc'])
        ->assertForbidden()->assertJsonPath('error.details.fields', ['salary']);
})->group('auth', 'tenant', 'sec');

it('checks the employee, the scope, the fields and the data in that order', function () {
    [$tenant, $admin] = Employees::person();
    $world = ScopeFixtures::world();
    $inside = Fx::employee($world['tenant'], 'IN', $world['dept']['SALES']);
    $outside = Fx::employee($world['tenant'], 'OUT', $world['dept']['SUPPORT']);
    [, $narrow] = Employees::person(['employee.update' => 'DEPARTMENT', 'employee.view' => 'DEPARTMENT'], $world['tenant'], $world['emp']['E-sales1']);
    $patch = fn (string $id, array $body) => Employees::call($narrow, $world['tenant'], 'PATCH', Employees::URI.'/'.$id, $body);

    $patch('0198a1c2-0000-7000-8000-0000000000ff', ['salary' => null])->assertNotFound();
    $patch(Employees::create($admin, $tenant), ['salary' => null])->assertNotFound();
    $patch($outside, ['salary' => null, 'email' => 'bad'])->assertForbidden()->assertJsonPath('error.details', null);
    $patch($inside, ['salary' => null, 'email' => 'bad'])->assertForbidden()->assertJsonPath('error.details.fields', ['salary']);
    $patch($inside, ['email' => 'bad'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->group('auth', 'tenant', 'sec');

it('refuses a salary written into a department the caller does not reach, before and after a move', function () {
    $world = ScopeFixtures::world();
    $mine = $world['dept']['SALES'];
    $theirs = $world['dept']['SUPPORT'];
    [, $token] = Employees::person(['employee.update' => 'DEPARTMENT', 'employee.view' => 'DEPARTMENT', 'employee.salary.update' => 'DEPARTMENT'], $world['tenant'], $world['emp']['E-sales1']);
    $inMine = Fx::employee($world['tenant'], 'IN-MINE', $mine);
    $inTheirs = Fx::employee($world['tenant'], 'IN-THEIRS', $theirs);
    $patch = fn (string $id, array $body) => Employees::call($token, $world['tenant'], 'PATCH', Employees::URI.'/'.$id, $body);
    $salary = ['amount' => 1, 'currency' => 'VND'];

    $patch($inMine, ['department_id' => $theirs, 'salary' => $salary])->assertForbidden()->assertJsonPath('error.details.fields', ['salary']);
    $patch($inTheirs, ['department_id' => $mine, 'salary' => $salary])->assertForbidden();
    $patch($inMine, ['salary' => $salary])->assertOk();

    expect(Fx::db()->table('employees')->where('id', $inMine)->value('department_id'))->toBe($mine)
        ->and(Fx::db()->table('employees')->where('id', $inTheirs)->value('salary'))->toBeNull();
})->group('auth', 'tenant', 'sec');

it('keeps a scoped caller inside their department when they create or move employees', function () {
    $world = ScopeFixtures::world();
    $mine = $world['dept']['SALES'];
    $theirs = $world['dept']['SUPPORT'];
    [, $token] = Employees::person(['employee.create' => 'DEPARTMENT', 'employee.update' => 'DEPARTMENT', 'employee.view' => 'DEPARTMENT'], $world['tenant'], $world['emp']['E-sales1']);
    $create = fn (array $extra) => Employees::call($token, $world['tenant'], 'POST', Employees::URI, ['employee_code' => 'N-'.random_int(1000, 9999), 'full_name' => 'New', 'email' => 'n'.random_int(1000, 9999).'@example.test', ...$extra]);

    $create(['department_id' => $mine])->assertCreated();
    $create(['department_id' => $theirs])->assertForbidden();
    $create([])->assertForbidden();
    $create(['department_id' => '0198a1c2-0000-7000-8000-0000000000ff'])->assertForbidden();

    $id = Fx::employee($world['tenant'], 'MOVER', $mine);
    Employees::call($token, $world['tenant'], 'PATCH', Employees::URI.'/'.$id, ['department_id' => $theirs])->assertForbidden();
    Employees::call($token, $world['tenant'], 'PATCH', Employees::URI.'/'.$id, ['department_id' => $world['dept']['NORTH']])->assertOk();
})->group('auth', 'tenant', 'sec');

it('tells a caller of the whole workspace that a department or position is not there', function () {
    [$tenant, $token] = Employees::person();
    $gone = Fx::department($tenant, 'GONE');
    Fx::db()->table('departments')->where('id', $gone)->update(['deleted_at' => now()]);

    Employees::call($token, $tenant, 'POST', Employees::URI, [...Employees::BODY, 'department_id' => $gone])->assertStatus(422)->assertJsonPath('error.code', 'department_not_found');
    Employees::call($token, $tenant, 'POST', Employees::URI, [...Employees::BODY, 'position_id' => '0198a1c2-0000-7000-8000-0000000000ff'])->assertStatus(422)->assertJsonPath('error.code', 'position_not_found');
    expect(Fx::db()->table('employees')->where('tenant_id', $tenant)->count())->toBe(0);
})->group('auth', 'tenant');

it('gives a position and a department to an employee and takes them away again with null', function () {
    [$tenant, $token] = Employees::person();
    $department = Fx::department($tenant, 'ENG');
    $position = Fx::position($tenant, 'DEV');
    $id = Employees::create($token, $tenant);

    $given = Employees::call($token, $tenant, 'PATCH', Employees::URI.'/'.$id, ['department_id' => $department, 'position_id' => $position])->assertOk();
    $taken = Employees::call($token, $tenant, 'PATCH', Employees::URI.'/'.$id, ['department_id' => null, 'position_id' => null])->assertOk();

    expect($given->json('data.department_id'))->toBe($department)
        ->and($given->json('data.position_id'))->toBe($position)
        ->and($taken->json('data.department_id'))->toBeNull()
        ->and($taken->json('data.position_id'))->toBeNull();
})->group('auth', 'tenant');

it('refuses bad data with validation_failed', function (array $body) {
    [$tenant, $token] = Employees::person();

    Employees::call($token, $tenant, 'POST', Employees::URI, [...Employees::BODY, ...$body])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(Fx::db()->table('employees')->where('tenant_id', $tenant)->count())->toBe(0);
})->group('auth', 'tenant')->with([
    'no code' => [['employee_code' => null]],
    'code with a space' => [['employee_code' => 'E 100']],
    'no name' => [['full_name' => '']],
    'name with a control character' => [['full_name' => "Jane\x07"]],
    'bad email' => [['email' => 'jane@']],
    'joined date not a date' => [['joined_date' => '2025-13-01']],
    'joined date in another format' => [['joined_date' => '01/03/2025']],
    'department not a uuid' => [['department_id' => 'ENG']],
    'salary not an object' => [['salary' => 15000000]],
    'salary amount negative [RF5]' => [['salary' => ['amount' => -1, 'currency' => 'VND']]],
    'salary amount decimal [RF5]' => [['salary' => ['amount' => 1.5, 'currency' => 'VND']]],
    'salary amount text [RF5]' => [['salary' => ['amount' => '100', 'currency' => 'VND']]],
    'salary currency lower case [RF5]' => [['salary' => ['amount' => 1, 'currency' => 'vnd']]],
    'salary without amount' => [['salary' => ['currency' => 'VND']]],
    'contract ends before it starts' => [['contract' => ['type' => 'FIXED', 'start_date' => '2025-03-01', 'end_date' => '2025-02-01']]],
    'contract without a type' => [['contract' => ['start_date' => '2025-03-01', 'end_date' => null]]],
    'national id with letters [RF2]' => [['national_id' => '07920100345A']],
    'national id of 11 digits [RF2]' => [['national_id' => '07920100345']],
    'date of birth in the future' => [['date_of_birth' => '2999-01-01']],
    'address too long' => [['address' => str_repeat('a', 501)]],
    'bank account too long' => [['bank_account' => str_repeat('1', 51)]],
]);

it('refuses a code, an email in any case and a national id in any form that are taken [RF2]', function () {
    [$tenant, $token] = Employees::person();
    Employees::create($token, $tenant);
    $other = ['employee_code' => 'E-101', 'full_name' => 'Other', 'email' => 'other@example.test', 'national_id' => '111111111'];

    Employees::call($token, $tenant, 'POST', Employees::URI, [...$other, 'employee_code' => 'E-100'])->assertStatus(409)->assertJsonPath('error.code', 'employee_code_taken');
    Employees::call($token, $tenant, 'POST', Employees::URI, [...$other, 'email' => 'JANE@Example.test'])->assertStatus(409)->assertJsonPath('error.code', 'employee_email_taken');
    $taken = Employees::call($token, $tenant, 'POST', Employees::URI, [...$other, 'national_id' => '079 201.003-456'])->assertStatus(409)->assertJsonPath('error.code', 'national_id_taken');

    expect(Employees::foundIn((string) $taken->getContent(), ['E-100', 'Jane']))->toBe([]);
})->group('auth', 'tenant');

it('changes only what is sent, and an empty body changes and audits nothing [RF5]', function () {
    [$tenant, $token] = Employees::person();
    $id = Employees::create($token, $tenant);
    $before = (array) Fx::db()->table('employees')->where('id', $id)->first();

    Employees::call($token, $tenant, 'PATCH', Employees::URI.'/'.$id, [])->assertOk()->assertJsonPath('data.full_name', 'Jane Doe');
    expect((array) Fx::db()->table('employees')->where('id', $id)->first())->toBe($before)
        ->and(Employees::auditCount($tenant, 'employee.updated'))->toBe(0);

    $changed = Employees::call($token, $tenant, 'PATCH', Employees::URI.'/'.$id, ['full_name' => 'Jane Smith', 'salary' => null])->assertOk();

    expect($changed->json('data.full_name'))->toBe('Jane Smith')
        ->and($changed->json('data.salary'))->toBeNull()
        ->and($changed->json('data.email'))->toBe('jane@example.test')
        ->and(Employees::auditCount($tenant, 'employee.updated'))->toBe(1);
})->group('auth', 'tenant');

it('does not let the body set what is not an employee field', function () {
    [$tenant, $token] = Employees::person();
    $other = Employees::create($token, $tenant, ['employee_code' => 'E-OTHER', 'email' => 'other@example.test', 'national_id' => '111111111']);
    $foreignTenant = Fx::tenant();

    $id = Employees::create($token, $tenant, ['employee_code' => 'E-200', 'email' => 'x@example.test', 'national_id' => '222222222', 'status' => 'TERMINATED', 'user_id' => Fx::user(), 'tenant_id' => $foreignTenant, 'id' => $other, 'national_id_index' => 'v1:forged', 'deleted_at' => '2020-01-01']);

    $row = (array) Fx::db()->table('employees')->where('id', $id)->first();
    expect($row['status'])->toBe('ACTIVE')
        ->and($row['user_id'])->toBeNull()
        ->and($row['tenant_id'])->toBe($tenant)
        ->and($row['id'])->not->toBe($other)
        ->and($row['national_id_index'])->not->toBe('v1:forged')
        ->and($row['deleted_at'])->toBeNull();
})->group('auth', 'tenant', 'sec');

it('changes the status through its own endpoint and refuses a status that does not exist', function () {
    [$tenant, $token] = Employees::person();
    $id = Employees::create($token, $tenant);

    Employees::call($token, $tenant, 'POST', Employees::URI.'/'.$id.'/status', ['status' => 'LEAVE', 'reason' => 'Maternity leave'])->assertOk()->assertJsonPath('data.status', 'LEAVE');
    Employees::call($token, $tenant, 'POST', Employees::URI.'/'.$id.'/status', ['status' => 'RETIRED'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    Employees::call($token, $tenant, 'POST', Employees::URI.'/'.$id.'/status', [])->assertStatus(422);
    Employees::call($token, $tenant, 'POST', Employees::URI.'/'.$id.'/status', ['status' => 'LEAVE'])->assertOk();

    expect(Fx::db()->table('employees')->where('id', $id)->value('status'))->toBe('LEAVE')
        ->and(Employees::auditCount($tenant, 'employee.status_changed'))->toBe(1);
})->group('auth', 'tenant');

it('refuses the status of an employee outside the scope', function () {
    $world = ScopeFixtures::world();
    [, $token] = Employees::person(['employee.update' => 'DEPARTMENT', 'employee.view' => 'DEPARTMENT'], $world['tenant'], $world['emp']['E-sales1']);

    Employees::call($token, $world['tenant'], 'POST', Employees::URI.'/'.$world['emp']['E-support'].'/status', ['status' => 'LEAVE'])->assertForbidden();
    Employees::call($token, $world['tenant'], 'POST', Employees::URI.'/'.$world['emp']['E-sales2'].'/status', ['status' => 'LEAVE'])->assertOk();
})->group('auth', 'tenant', 'sec');

it('deletes an employee, refuses one a member is linked to, and refuses one outside the scope', function () {
    $world = ScopeFixtures::world();
    [, $token] = Employees::person(['employee.delete' => 'DEPARTMENT', 'employee.view' => 'DEPARTMENT'], $world['tenant'], $world['emp']['E-sales1']);
    $linked = $world['emp']['E-north'];
    Fx::membership($world['tenant'], Fx::user(), 'ACTIVE', $linked);

    Employees::call($token, $world['tenant'], 'DELETE', Employees::URI.'/'.$world['emp']['E-support'])->assertForbidden();
    Employees::call($token, $world['tenant'], 'DELETE', Employees::URI.'/'.$linked)->assertStatus(409)->assertJsonPath('error.code', 'employee_linked_to_member');
    Employees::call($token, $world['tenant'], 'DELETE', Employees::URI.'/'.$world['emp']['E-sales2'])->assertNoContent();
    Employees::call($token, $world['tenant'], 'DELETE', Employees::URI.'/'.$world['emp']['E-sales2'])->assertNotFound();

    expect(Fx::db()->table('employees')->where('id', $world['emp']['E-sales2'])->value('deleted_at'))->not->toBeNull()
        ->and(Fx::db()->table('employees')->where('id', $linked)->value('deleted_at'))->toBeNull()
        ->and(Employees::auditCount($world['tenant'], 'employee.deleted'))->toBe(1);
})->group('auth', 'tenant', 'sec');

it('is closed to someone without the permission of the route', function (string $method, string $permission) {
    $all = array_diff_key(Employees::ALL_GRANTS, [$permission => 1]);
    [$tenant, $token] = Employees::person($all);
    $id = Fx::employee($tenant, 'E-1');
    $uri = ['POST' => Employees::URI, 'PATCH' => Employees::URI.'/'.$id, 'DELETE' => Employees::URI.'/'.$id, 'STATUS' => Employees::URI.'/'.$id.'/status', 'GET' => Employees::URI.'/'.$id][$method];

    Employees::call($token, $tenant, $method === 'STATUS' ? 'POST' : $method, $uri, Employees::BODY)->assertForbidden();
})->group('auth', 'tenant', 'sec')->with([['POST', 'employee.create'], ['PATCH', 'employee.update'], ['STATUS', 'employee.update'], ['DELETE', 'employee.delete'], ['GET', 'employee.view']]);
