<?php

use App\Modules\HRM\Application\Imports\EmployeeImportColumns;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Support\Csv\CsvLimits;
use App\Shared\Support\Csv\CsvReader;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-08, step 8.3: exporting employees to a CSV file, over real HTTP. The file is the list of the person (the same scope,
// filters and orders), with confidential columns only for those who may see them, and the audit is written before the answer.

const EXPORT_URI = '/api/v1/employees/export';
const EXPORT_PLAIN = ['employee_code', 'full_name', 'email', 'phone', 'joined_date', 'department_code', 'position_code'];
const EXPORT_BASE_GRANTS = ['employee.export' => 'TENANT', 'employee.view' => 'TENANT'];

/**
 * The scope fixtures (departments HQ > SALES > NORTH > FIELD, HQ > SUPPORT and seven employees) and a person who may export.
 *
 * @param  array<string, string>  $grants  permission => scope
 * @return array{tenant: string, dept: array<string, string>, emp: array<string, string>, user: string, headers: array<string, string>}
 */
function exportWorld(array $grants = EXPORT_BASE_GRANTS, ?string $actorEmployee = null): array
{
    $world = ScopeFixtures::world();
    $actor = ScopeFixtures::person($world['tenant'], $actorEmployee === null ? null : $world['emp'][$actorEmployee], $grants);

    return $world + ['user' => (string) $actor->id, 'headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($actor), 'X-Tenant-ID' => $world['tenant']]];
}

/**
 * @param  array{headers: array<string, string>}  $world
 * @param  array<string, mixed>  $query
 * @return TestResponse<Response>
 */
function exportGet(array $world, array $query = []): TestResponse
{
    return Http::send('GET', EXPORT_URI.($query === [] ? '' : '?'.http_build_query($query)), $world['headers']);
}

/**
 * The rows of a file that was answered, each by the name of its columns.
 *
 * @param  TestResponse<Response>  $response
 * @return list<array<string, string>>
 */
function exportTable(TestResponse $response): array
{
    $document = CsvReader::read((string) $response->getContent(), CsvLimits::fromConfig());

    return array_values(array_map(fn (array $cells): array => array_combine($document->headers, array_pad($cells, count($document->headers), '')), $document->rows));
}

/**
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function exportHeader(TestResponse $response): array
{
    return CsvReader::read((string) $response->getContent(), CsvLimits::fromConfig())->headers;
}

/**
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function exportCodes(TestResponse $response): array
{
    return array_column(exportTable($response), 'employee_code');
}

/**
 * The row of one employee in a file that was answered.
 *
 * @param  TestResponse<Response>  $response
 * @return array<string, string>
 */
function exportRow(TestResponse $response, string $code): array
{
    foreach (exportTable($response) as $row) {
        if ($row['employee_code'] === $code) {
            return $row;
        }
    }

    throw new RuntimeException("The file has no row for {$code}.");
}

/**
 * Fills columns of an employee the way the application does (encrypted, with the blind index).
 *
 * @param  array<string, mixed>  $attributes
 */
function exportFill(string $tenant, string $code, array $attributes): void
{
    TenantRun::as($tenant, function () use ($code, $attributes): void {
        Employee::query()->where('employee_code', $code)->firstOrFail()->forceFill($attributes)->save();
    });
}

/**
 * The entries of the audit log of a workspace with this action.
 *
 * @return list<array{actor_id: string|null, raw: string, values: array<string, mixed>}>
 */
function exportAudit(string $tenant, string $action): array
{
    $entries = [];
    foreach (Fx::db()->table('audit_logs')->where('tenant_id', $tenant)->where('action', $action)->get() as $entry) {
        $raw = (string) $entry->new_values;
        $entries[] = ['actor_id' => $entry->actor_id === null ? null : (string) $entry->actor_id, 'raw' => $raw, 'values' => (array) json_decode($raw, true)];
    }

    return $entries;
}

const EXPORT_SECRETS = ['employee.salary.view' => 'TENANT', 'employee.contract.view' => 'TENANT', 'employee.personal_data.view' => 'TENANT'];

it('answers the employees of the workspace as a file of its own, with the columns an import reads', function () {
    $w = exportWorld();
    ScopeFixtures::world(); // another workspace with the same codes: none of its employees may be in the file
    Fx::db()->table('employees')->where('employee_code', 'E-sales1')->where('tenant_id', $w['tenant'])->update(['phone' => '0901234567', 'joined_date' => '2025-03-01']);

    $response = exportGet($w)->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('text/csv; charset=UTF-8')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment; filename="employees-')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and(str_starts_with((string) $response->getContent(), "\xEF\xBB\xBF"))->toBeTrue()
        ->and(exportHeader($response))->toBe(EXPORT_PLAIN)
        ->and(EmployeeImportColumns::unknown(exportHeader($response)))->toBe([])
        // By name, as the list does, and only this workspace's.
        ->and(exportCodes($response))->toBe(['E-field', 'E-hq', 'E-loose', 'E-north', 'E-sales1', 'E-sales2', 'E-support'])
        ->and(exportRow($response, 'E-sales1'))->toMatchArray(['full_name' => 'Emp E-sales1', 'phone' => '0901234567', 'joined_date' => '2025-03-01', 'department_code' => 'SALES', 'position_code' => ''])
        ->and(exportRow($response, 'E-loose')['department_code'])->toBe('');
})->group('auth', 'tenant');

it('answers only the employees the scope of employee.view reaches, and a filter only narrows', function () {
    $w = exportWorld(['employee.export' => 'TENANT', 'employee.view' => 'DEPARTMENT'], 'E-sales1');

    $all = exportGet($w)->assertOk();
    $filtered = exportGet($w, ['filter' => ['department_id' => $w['dept']['NORTH']]])->assertOk();
    $outside = exportGet($w, ['filter' => ['department_id' => $w['dept']['SUPPORT']]])->assertOk();

    expect(exportCodes($all))->toBe(['E-field', 'E-north', 'E-sales1', 'E-sales2'])
        ->and(exportCodes($filtered))->toBe(['E-north'])
        ->and(exportCodes($outside))->toBe([]);
})->group('auth', 'tenant', 'sec');

it('takes the search, the other filters and the order of the list, and has no pages', function () {
    $w = exportWorld();
    Fx::db()->table('employees')->where('employee_code', 'E-north')->where('tenant_id', $w['tenant'])->update(['status' => 'LEAVE']);

    expect(exportCodes(exportGet($w, ['filter' => ['q' => 'sales'], 'sort' => '-employee_code'])->assertOk()))->toBe(['E-sales2', 'E-sales1'])
        ->and(exportCodes(exportGet($w, ['filter' => ['status' => 'LEAVE']])->assertOk()))->toBe(['E-north'])
        ->and(exportCodes(exportGet($w, ['per_page' => 2, 'page' => 2])->assertOk()))->toHaveCount(7)
        ->and(exportGet($w, ['sort' => 'email'])->assertStatus(422)->json('error.code'))->toBe('validation_failed')
        ->and(exportGet($w, ['filter' => ['department_id' => 'nope']])->assertStatus(422)->json('error.code'))->toBe('validation_failed');
})->group('auth', 'tenant');

it('leaves out the employees that were deleted', function () {
    $w = exportWorld();
    Fx::db()->table('employees')->where('employee_code', 'E-hq')->where('tenant_id', $w['tenant'])->update(['deleted_at' => now()]);

    expect(exportCodes(exportGet($w)->assertOk()))->not->toContain('E-hq')->toHaveCount(6);
})->group('auth', 'tenant');

it('has the confidential columns only for a person who may see them, and fills them row by row where the scope reaches', function () {
    $w = exportWorld(EXPORT_BASE_GRANTS + ['employee.salary.view' => 'DEPARTMENT', 'employee.personal_data.view' => 'TENANT'], 'E-sales1');
    exportFill($w['tenant'], 'E-sales1', ['salary' => ['amount' => 15000000, 'currency' => 'VND'], 'national_id' => '079201003456', 'bank_account' => '9704221234567890']);
    exportFill($w['tenant'], 'E-hq', ['salary' => ['amount' => 99000000, 'currency' => 'USD'], 'national_id' => '079201003999', 'contract' => ['type' => 'PERMANENT', 'start_date' => '2025-03-01']]);

    $response = exportGet($w)->assertOk();

    expect(exportHeader($response))->toBe([...EXPORT_PLAIN, 'salary', 'salary_currency', 'national_id', 'date_of_birth', 'address', 'bank_account'])
        // In the department of the person: the salary too. Outside it: the cell is empty, though the column is there.
        ->and(exportRow($response, 'E-sales1'))->toMatchArray(['salary' => '15000000', 'salary_currency' => 'VND', 'national_id' => '079201003456', 'bank_account' => '9704221234567890'])
        ->and(exportRow($response, 'E-hq'))->toMatchArray(['salary' => '', 'salary_currency' => '', 'national_id' => '079201003999'])
        ->and((string) $response->getContent())->not->toContain('99000000')->and((string) $response->getContent())->not->toContain('PERMANENT');
})->group('auth', 'tenant', 'sec');

it('has no confidential column and none of their values for a person who may see none', function () {
    $w = exportWorld();
    exportFill($w['tenant'], 'E-sales1', ['salary' => ['amount' => 15000000, 'currency' => 'VND'], 'national_id' => '079201003456', 'address' => '12 Nguyen Hue']);

    $response = exportGet($w)->assertOk();

    expect(exportHeader($response))->toBe(EXPORT_PLAIN)
        ->and((string) $response->getContent())->not->toContain('15000000')->and((string) $response->getContent())->not->toContain('079201003456')->and((string) $response->getContent())->not->toContain('Nguyen Hue')
        ->and(exportAudit($w['tenant'], 'employee.confidential_read'))->toBe([]);
})->group('auth', 'tenant', 'sec');

it('puts a quote in front of a cell that a spreadsheet would take for a formula', function (string $text) {
    $w = exportWorld(EXPORT_BASE_GRANTS + EXPORT_SECRETS);
    Fx::db()->table('employees')->where('employee_code', 'E-hq')->where('tenant_id', $w['tenant'])->update(['full_name' => $text]);
    exportFill($w['tenant'], 'E-hq', ['address' => $text]);

    $row = exportRow(exportGet($w)->assertOk(), 'E-hq');

    expect($row['full_name'])->toBe("'".$text)->and($row['address'])->toBe("'".$text);
})->with(['equals' => ['=HYPERLINK("http://x.test")'], 'plus' => ['+1+1'], 'minus' => ['-2+3'], 'at' => ['@SUM(A1)'], 'tab' => ["\tcmd"]])->group('auth', 'tenant', 'sec');

it('refuses, with 422, an export of more employees than the limit, and writes nothing in the audit log', function () {
    $w = exportWorld();
    config(['imports.export_max_rows' => 3]);

    $refused = exportGet($w)->assertStatus(422);

    expect($refused->json('error.code'))->toBe('export_too_large')
        ->and($refused->json('error.details'))->toBe(['limit' => 3, 'count' => 7])
        ->and(exportAudit($w['tenant'], 'employee.exported'))->toBe([]);

    $narrow = exportGet($w, ['filter' => ['department_id' => $w['dept']['SALES']]])->assertOk();
    expect(exportCodes($narrow))->toBe(['E-sales1', 'E-sales2']);

    config(['imports.export_max_rows' => 7]);
    expect(exportCodes(exportGet($w)->assertOk()))->toHaveCount(7);
})->group('auth', 'tenant');

it('answers a file with only the header when nobody is left', function () {
    $w = exportWorld();

    $response = exportGet($w, ['filter' => ['q' => 'nobody-is-called-this']])->assertOk();

    expect(exportHeader($response))->toBe(EXPORT_PLAIN)->and(exportTable($response))->toBe([]);
})->group('auth', 'tenant');

it('is one entry in the audit log, by the person who asked, with the names of the filters and never what was looked for', function () {
    $w = exportWorld();

    exportGet($w, ['filter' => ['q' => 'topsecret', 'status' => 'ACTIVE'], 'sort' => '-employee_code'])->assertOk();

    $entries = exportAudit($w['tenant'], 'employee.exported');
    expect($entries)->toHaveCount(1)
        ->and($entries[0]['actor_id'])->toBe($w['user'])
        ->and($entries[0]['values'])->toMatchArray(['count' => 0, 'columns' => EXPORT_PLAIN, 'sort' => '-employee_code'])
        ->and($entries[0]['values']['filters'])->toEqualCanonicalizing(['q', 'status'])
        ->and($entries[0]['raw'])->not->toContain('topsecret');
})->group('auth', 'tenant', 'sec');

it('records the confidential fields that the file holds, for whom, and never their values', function () {
    $w = exportWorld(EXPORT_BASE_GRANTS + ['employee.salary.view' => 'DEPARTMENT', 'employee.personal_data.view' => 'TENANT'], 'E-sales1');
    exportFill($w['tenant'], 'E-sales1', ['salary' => ['amount' => 15000000, 'currency' => 'VND'], 'national_id' => '079201003456']);

    exportGet($w)->assertOk();

    $entries = exportAudit($w['tenant'], 'employee.confidential_read');
    $values = $entries[0]['values'] ?? [];
    expect($entries)->toHaveCount(1)
        ->and($entries[0]['actor_id'])->toBe($w['user'])
        ->and($values['fields'])->toBe(['address', 'bank_account', 'date_of_birth', 'national_id', 'salary'])
        ->and($values['count'])->toBe(7)
        ->and($values['employee_ids'])->toHaveCount(7)->toContain($w['emp']['E-sales1'])
        ->and($values['export'])->toBeTrue()
        ->and($entries[0]['raw'])->not->toContain('15000000')->and($entries[0]['raw'])->not->toContain('079201003456');
})->group('auth', 'tenant', 'sec');

it('answers nothing when the audit log cannot be written', function () {
    $w = exportWorld(EXPORT_BASE_GRANTS + EXPORT_SECRETS);
    app()->instance(AuditLogger::class, new class implements AuditLogger
    {
        public function record(string $action, ?string $resourceType = null, ?string $resourceId = null, array $oldValues = [], array $newValues = [], ?string $connection = null, ?string $actorId = null): void
        {
            throw new RuntimeException('the audit log is down');
        }
    });

    $response = exportGet($w);

    expect($response->status())->toBe(500)
        ->and((string) $response->getContent())->not->toContain('E-hq')->and((string) $response->getContent())->not->toContain('@example.test');
})->group('auth', 'tenant', 'sec');

it('is for people with employee.export who may also see employees, and for nobody else', function (array $grants) {
    $w = exportWorld($grants);

    exportGet($w)->assertForbidden();
})->with([
    'export only' => [['employee.export' => 'TENANT']],
    'view only' => [['employee.view' => 'TENANT']],
    'import and create' => [['employee.import' => 'TENANT', 'employee.create' => 'TENANT']],
    'nothing' => [[]],
])->group('auth', 'tenant', 'sec');

it('asks for a person, not for an integration token, and not for nobody', function () {
    $w = exportWorld();
    Http::send('GET', EXPORT_URI, ['X-Tenant-ID' => $w['tenant']])->assertUnauthorized();

    $token = Fx::integrationToken($w['tenant'], 'ERP', null, 's3cret').'|s3cret';
    Http::send('GET', EXPORT_URI, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $w['tenant']])->assertForbidden();
})->group('auth', 'tenant', 'sec');

it('reads a long list in chunks, with a few queries and not one for every employee', function () {
    $w = exportWorld(EXPORT_BASE_GRANTS + EXPORT_SECRETS);
    $rows = array_map(fn (int $n): array => [
        'id' => (string) Str::uuid(), 'tenant_id' => $w['tenant'], 'department_id' => $n % 2 === 0 ? $w['dept']['SALES'] : $w['dept']['NORTH'],
        'employee_code' => sprintf('BIG-%04d', $n), 'full_name' => sprintf('Big %04d', $n), 'email' => "big-{$n}@example.test",
    ], range(1, 1300));
    foreach (array_chunk($rows, 500) as $chunk) {
        Fx::db()->table('employees')->insert($chunk);
    }

    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    $response = exportGet($w)->assertOk();

    $codes = exportCodes($response);
    expect($codes)->toHaveCount(1307)
        ->and(array_slice($codes, 0, 2))->toBe(['BIG-0001', 'BIG-0002'])
        ->and(count(array_unique($codes)))->toBe(1307)
        ->and($queries)->toBeLessThan(60);
})->group('auth', 'tenant', 'perf');

it('exports ten thousand employees, confidential columns included, with a few dozen queries and not one for every employee', function () {
    $w = exportWorld(EXPORT_BASE_GRANTS + ['employee.salary.view' => 'TENANT', 'employee.personal_data.view' => 'TENANT']);
    $rows = array_map(fn (int $n): array => [
        'id' => (string) Str::uuid(), 'tenant_id' => $w['tenant'], 'department_id' => $n % 2 === 0 ? $w['dept']['SALES'] : $w['dept']['NORTH'],
        'employee_code' => sprintf('BIG-%05d', $n), 'full_name' => sprintf('Big %05d', $n), 'email' => "big-{$n}@example.test",
    ], range(1, 9993));
    foreach (array_chunk($rows, 500) as $chunk) {
        Fx::db()->table('employees')->insert($chunk);
    }

    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    $started = microtime(true);
    $response = exportGet($w)->assertOk();
    $seconds = microtime(true) - $started;

    expect(exportTable($response))->toHaveCount(10000)
        ->and($queries)->toBeLessThan(100)
        ->and($seconds)->toBeLessThan(30)
        ->and(exportAudit($w['tenant'], 'employee.exported'))->toHaveCount(1);
})->group('auth', 'tenant', 'perf');

it('answers only the own record for the OWN scope and only the people of the same teams for the TEAM scope, whatever the filters ask', function (string $scope, array $expected) {
    $w = exportWorld(['employee.export' => 'TENANT', 'employee.view' => $scope], 'E-sales1');
    $sales = Fx::team($w['tenant'], $w['dept']['SALES'], 'Sales team');
    $support = Fx::team($w['tenant'], $w['dept']['SUPPORT'], 'Support team');
    Fx::teamMember($w['tenant'], $sales, $w['emp']['E-sales1']);
    Fx::teamMember($w['tenant'], $sales, $w['emp']['E-field']);
    Fx::teamMember($w['tenant'], $support, $w['emp']['E-support']);

    $asked = [
        'nothing' => [],
        'a department outside' => ['filter' => ['department_id' => $w['dept']['SUPPORT']]],
        'a search that matches everybody' => ['filter' => ['q' => 'Emp']],
    ];

    foreach ($asked as $name => $query) {
        $codes = exportCodes(exportGet($w, $query)->assertOk());
        // A filter only narrows, so what it leaves is inside what the scope reaches.
        expect(array_diff($codes, $expected))->toBe([], "the file for {$name} holds somebody outside the scope");
    }
    expect(exportCodes(exportGet($w)->assertOk()))->toEqualCanonicalizing($expected);
})->with([
    'OWN' => ['OWN', ['E-sales1']],
    'TEAM' => ['TEAM', ['E-field', 'E-sales1']],
])->group('auth', 'tenant', 'sec');
