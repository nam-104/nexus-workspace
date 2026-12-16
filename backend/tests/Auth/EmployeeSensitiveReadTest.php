<?php

use App\Shared\Contracts\AuditLogger;
use Tests\Support\Employees;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P2-03, step 5: the confidential fields of an employee leave the response when the caller may not see them, on
// every endpoint that returns an employee, and every response that does show one is written in the audit log first.

const CONFIDENTIAL_FIELDS = ['salary', 'contract', 'national_id', 'date_of_birth', 'address', 'bank_account'];

/**
 * The newest read entry of the workspace.
 */
function lastRead(string $tenant): stdClass
{
    return Fx::db()->table('audit_logs')->where('tenant_id', $tenant)->where('action', 'employee.confidential_read')->orderByDesc('id')->first()
        ?? throw new RuntimeException('The workspace has no read entry.');
}

/**
 * The confidential fields a response shows for an employee row.
 *
 * @param  array<string, mixed>  $row
 * @return list<string>
 */
function shownFields(array $row): array
{
    return array_values(array_filter(CONFIDENTIAL_FIELDS, fn (string $field): bool => array_key_exists($field, $row)));
}

it('shows each group of confidential fields only to a caller who holds its view permission', function (array $grants, array $expected) {
    [$tenant, $admin] = Employees::person();
    $id = Employees::create($admin, $tenant);
    [, $token] = Employees::person(['employee.view' => 'TENANT', ...$grants], $tenant);

    $one = Employees::call($token, $tenant, 'GET', Employees::URI.'/'.$id)->assertOk();
    $list = Employees::call($token, $tenant, 'GET', Employees::URI)->assertOk();

    expect(shownFields($one->json('data')))->toBe($expected)
        ->and(shownFields($list->json('data.0')))->toBe($expected);
})->group('auth', 'tenant', 'sec')->with([
    'nothing' => [[], []],
    'salary' => [['employee.salary.view' => 'TENANT'], ['salary']],
    'contract' => [['employee.contract.view' => 'TENANT'], ['contract']],
    'personal data' => [['employee.personal_data.view' => 'TENANT'], ['national_id', 'date_of_birth', 'address', 'bank_account']],
    'everything' => [['employee.salary.view' => 'TENANT', 'employee.contract.view' => 'TENANT', 'employee.personal_data.view' => 'TENANT'], CONFIDENTIAL_FIELDS],
]);

it('does not even name a confidential field to a caller who may not see it, instead of null', function () {
    [$tenant, $admin] = Employees::person();
    $id = Employees::create($admin, $tenant);
    [, $token] = Employees::person(['employee.view' => 'TENANT'], $tenant);

    $content = (string) Employees::call($token, $tenant, 'GET', Employees::URI.'/'.$id)->assertOk()->getContent();

    foreach ([...CONFIDENTIAL_FIELDS, '079201003456', '15000000', 'Nguyen Hue'] as $needle) {
        expect($content)->not->toContain($needle);
    }
})->group('auth', 'tenant', 'sec');

it('shows a confidential field on the employees the scope of its permission reaches and on no others', function () {
    $world = ScopeFixtures::world();
    [$tenant, $admin] = Employees::person(null, $world['tenant']);
    $inMine = Employees::create($admin, $tenant, ['employee_code' => 'X-IN', 'email' => 'in@example.test', 'national_id' => '111111111', 'department_id' => $world['dept']['SALES']]);
    $inTheirs = Employees::create($admin, $tenant, ['employee_code' => 'X-OUT', 'email' => 'out@example.test', 'national_id' => '222222222', 'department_id' => $world['dept']['SUPPORT']]);
    [, $token] = Employees::person(['employee.view' => 'TENANT', 'employee.personal_data.view' => 'DEPARTMENT'], $tenant, $world['emp']['E-sales1']);

    $rows = array_column(Employees::call($token, $tenant, 'GET', Employees::URI.'?per_page=100')->assertOk()->json('data'), null, 'id');

    expect(shownFields($rows[$inMine]))->toBe(['national_id', 'date_of_birth', 'address', 'bank_account'])
        ->and(shownFields($rows[$inTheirs]))->toBe([])
        ->and(shownFields($rows[$world['emp']['E-support']]))->toBe([]);
})->group('auth', 'tenant', 'sec');

it('refuses to show one employee outside the scope of employee.view', function () {
    $world = ScopeFixtures::world();
    [, $token] = Employees::person(['employee.view' => 'DEPARTMENT'], $world['tenant'], $world['emp']['E-sales1']);

    Employees::call($token, $world['tenant'], 'GET', Employees::URI.'/'.$world['emp']['E-sales2'])->assertOk();
    Employees::call($token, $world['tenant'], 'GET', Employees::URI.'/'.$world['emp']['E-support'])->assertForbidden();
    Employees::call($token, $world['tenant'], 'GET', Employees::URI.'/0198a1c2-0000-7000-8000-0000000000ff')->assertNotFound();
})->group('auth', 'tenant', 'sec');

it('writes one audit entry for a list that shows confidential fields, naming the employees and the fields, never the values', function () {
    [$tenant, $admin] = Employees::person();
    $first = Employees::create($admin, $tenant);
    $second = Employees::create($admin, $tenant, ['employee_code' => 'E-101', 'email' => 'b@example.test', 'national_id' => '111111111']);
    $reads = fn () => Fx::db()->table('audit_logs')->where('tenant_id', $tenant)->where('action', 'employee.confidential_read');
    $before = $reads()->count();
    [, $token] = Employees::person(['employee.view' => 'TENANT', 'employee.salary.view' => 'TENANT', 'employee.contract.view' => 'TENANT'], $tenant);

    Employees::call($token, $tenant, 'GET', Employees::URI)->assertOk();

    $entry = lastRead($tenant);
    $new = json_decode((string) $entry->new_values, true);

    expect($reads()->count())->toBe($before + 1)
        ->and($entry->resource_type)->toBe('employee')
        ->and($entry->resource_id)->toBeNull()
        ->and($new['count'])->toBe(2)
        ->and($new['employee_ids'])->toEqualCanonicalizing([$first, $second])
        ->and($new['fields'])->toEqualCanonicalizing(['salary', 'contract'])
        ->and(Employees::foundIn((string) json_encode($new), ['15000000', 'PERMANENT']))->toBe([]);
})->group('auth', 'tenant', 'sec');

it('names the employee in the audit entry of a single record, and writes none when nothing confidential is shown', function () {
    [$tenant, $admin] = Employees::person();
    $id = Employees::create($admin, $tenant);
    $reads = fn () => Fx::db()->table('audit_logs')->where('tenant_id', $tenant)->where('action', 'employee.confidential_read')->count();
    $before = $reads();
    [, $plain] = Employees::person(['employee.view' => 'TENANT'], $tenant);
    [, $reader] = Employees::person(['employee.view' => 'TENANT', 'employee.personal_data.view' => 'TENANT'], $tenant);

    Employees::call($plain, $tenant, 'GET', Employees::URI.'/'.$id)->assertOk();
    Employees::call($plain, $tenant, 'GET', Employees::URI)->assertOk();
    expect($reads())->toBe($before);

    Employees::call($reader, $tenant, 'GET', Employees::URI.'/'.$id)->assertOk();
    $entry = lastRead($tenant);

    expect($reads())->toBe($before + 1)
        ->and($entry->resource_id)->toBe($id)
        ->and(json_decode((string) $entry->new_values, true)['fields'])->toEqualCanonicalizing(['national_id', 'date_of_birth', 'address', 'bank_account']);
})->group('auth', 'tenant', 'sec');

it('writes the read entry on create, change and status as well, since they return the employee', function () {
    [$tenant, $token] = Employees::person();
    $reads = fn () => Fx::db()->table('audit_logs')->where('tenant_id', $tenant)->where('action', 'employee.confidential_read')->count();

    $id = Employees::create($token, $tenant);
    expect($reads())->toBe(1);

    Employees::call($token, $tenant, 'PATCH', Employees::URI.'/'.$id, ['full_name' => 'Jane Smith'])->assertOk();
    expect($reads())->toBe(2);

    Employees::call($token, $tenant, 'POST', Employees::URI.'/'.$id.'/status', ['status' => 'LEAVE'])->assertOk();
    expect($reads())->toBe(3);
})->group('auth', 'tenant', 'sec');

it('fails closed: when the read entry cannot be written, nobody gets the data', function (string $method, string $uri, array $body) {
    [$tenant, $token] = Employees::person();
    $id = Employees::create($token, $tenant);
    $real = app(AuditLogger::class);
    app()->instance(AuditLogger::class, new class($real) implements AuditLogger
    {
        public function __construct(private readonly AuditLogger $inner) {}

        public function record(string $action, ?string $resourceType = null, ?string $resourceId = null, array $oldValues = [], array $newValues = [], ?string $connection = null, ?string $actorId = null): void
        {
            if ($action === 'employee.confidential_read') {
                throw new RuntimeException('the audit log is down');
            }
            $this->inner->record($action, $resourceType, $resourceId, $oldValues, $newValues, $connection, $actorId);
        }
    });

    $response = Employees::call($token, $tenant, $method, str_replace('{id}', $id, $uri), $body);

    expect($response->status())->toBe(500);
    foreach (['079201003456', '15000000', 'Nguyen Hue', '"salary"'] as $needle) {
        expect((string) $response->getContent())->not->toContain($needle);
    }
})->group('auth', 'tenant', 'sec')->with([
    'show' => ['GET', '/api/v1/employees/{id}', []],
    'list' => ['GET', '/api/v1/employees', []],
    'create' => ['POST', '/api/v1/employees', ['employee_code' => 'E-NEW', 'full_name' => 'New', 'email' => 'new@example.test', 'salary' => ['amount' => 15000000, 'currency' => 'VND'], 'national_id' => '333333333']],
    'change' => ['PATCH', '/api/v1/employees/{id}', ['full_name' => 'Changed']],
    'status' => ['POST', '/api/v1/employees/{id}/status', ['status' => 'LEAVE']],
]);

it('rolls back the change when its response cannot be audited', function () {
    [$tenant, $token] = Employees::person();
    $id = Employees::create($token, $tenant);
    $real = app(AuditLogger::class);
    app()->instance(AuditLogger::class, new class($real) implements AuditLogger
    {
        public function __construct(private readonly AuditLogger $inner) {}

        public function record(string $action, ?string $resourceType = null, ?string $resourceId = null, array $oldValues = [], array $newValues = [], ?string $connection = null, ?string $actorId = null): void
        {
            if ($action === 'employee.confidential_read') {
                throw new RuntimeException('the audit log is down');
            }
            $this->inner->record($action, $resourceType, $resourceId, $oldValues, $newValues, $connection, $actorId);
        }
    });

    Employees::call($token, $tenant, 'PATCH', Employees::URI.'/'.$id, ['full_name' => 'Changed'])->assertStatus(500);

    expect(Fx::db()->table('employees')->where('id', $id)->value('full_name'))->toBe('Jane Doe');
})->group('auth', 'tenant', 'sec');
