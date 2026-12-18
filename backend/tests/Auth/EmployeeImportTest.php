<?php

use App\Modules\HRM\Application\Imports\RunEmployeeImport;
use App\Modules\HRM\Infrastructure\Jobs\ImportEmployees;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\DepartmentRegistry;
use App\Shared\Contracts\PositionRegistry;
use App\Shared\Infrastructure\Storage\TenantStorage;
use App\Shared\Security\Hashing\BlindIndex;
use App\Shared\Support\Csv\CsvWriter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;
use Tests\Support\ThrowawayDisk;

// Task P2-08, step 8.2: importing employees from a CSV file, over real HTTP with the queue that runs a job at once (the job
// starts when the request has committed, so the answer to the upload says PENDING and the import is read afterwards).

beforeEach(fn () => ThrowawayDisk::create());
afterEach(fn () => ThrowawayDisk::destroy());

const IMPORT_URI = '/api/v1/employees/imports';
const IMPORT_BASE = ['employee_code', 'full_name', 'email', 'phone', 'joined_date', 'department_code', 'position_code'];
const IMPORT_SECRETS = ['employee.salary.update' => 'TENANT', 'employee.contract.update' => 'TENANT', 'employee.personal_data.update' => 'TENANT'];

/**
 * A workspace of the scope fixtures (departments HQ, SALES, NORTH, FIELD, SUPPORT and seven employees) with a position DEV,
 * and a person who may import.
 *
 * @param  array<string, string>  $grants  permission => scope
 * @return array{tenant: string, dept: array<string, string>, emp: array<string, string>, position: string, user: string, headers: array<string, string>}
 */
function importWorld(array $grants = ['employee.import' => 'TENANT', 'employee.create' => 'TENANT'], ?string $actorEmployee = null): array
{
    $world = ScopeFixtures::world();
    $position = Fx::position($world['tenant'], 'DEV');
    $actor = ScopeFixtures::person($world['tenant'], $actorEmployee === null ? null : $world['emp'][$actorEmployee], $grants);

    return $world + ['position' => $position, 'user' => (string) $actor->id, 'headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($actor), 'X-Tenant-ID' => $world['tenant']]];
}

/**
 * @param  list<string>  $header
 * @param  array<int, array<int, mixed>>  $rows
 */
function importCsv(array $header, array $rows, bool $bom = true): string
{
    $stream = fopen('php://memory', 'r+') ?: throw new RuntimeException('No stream.');
    $writer = new CsvWriter($stream, $bom);
    $writer->write($header);
    foreach ($rows as $row) {
        $writer->write(array_values($row));
    }
    rewind($stream);
    $content = (string) stream_get_contents($stream);
    fclose($stream);

    return $content;
}

/** @return list<string> a row of the base columns */
function importRow(string $code, string $name = 'Jane Doe', ?string $email = null, string $department = '', string $position = ''): array
{
    return [$code, $name, $email ?? strtolower($code).'@example.test', '0901234567', '2025-03-01', $department, $position];
}

/**
 * @param  array{tenant: string, headers: array<string, string>, user: string}  $world
 * @return TestResponse<Response>
 */
function importUpload(array $world, string $content, string $mode = 'commit'): TestResponse
{
    return Http::upload(IMPORT_URI, $world['headers'], ['mode' => $mode], $content);
}

/**
 * @param  array{tenant: string, headers: array<string, string>, user: string}  $world
 * @return TestResponse<Response>
 */
function importShow(array $world, string $id): TestResponse
{
    return Http::send('GET', IMPORT_URI.'/'.$id, $world['headers']);
}

/**
 * Uploads a file and reads the import once the queue has done with it.
 *
 * @param  array{tenant: string, headers: array<string, string>, user: string}  $world
 * @return TestResponse<Response>
 */
function importRun(array $world, string $content, string $mode = 'commit'): TestResponse
{
    $accepted = importUpload($world, $content, $mode)->assertStatus(202);

    return importShow($world, (string) $accepted->json('data.id'))->assertOk();
}

function importEmployee(string $tenant, string $code): Employee
{
    return TenantRun::as($tenant, fn () => Employee::query()->where('employee_code', $code)->firstOrFail());
}

function importHas(string $tenant, string $code): bool
{
    return TenantRun::as($tenant, fn () => Employee::query()->where('employee_code', $code)->exists());
}

function importCount(string $tenant): int
{
    return Fx::db()->table('employees')->where('tenant_id', $tenant)->whereNull('deleted_at')->count();
}

/** @return list<string> the files that are in the temporary folder of imports of any workspace */
function importFiles(): array
{
    return array_values(array_filter(ThrowawayDisk::tree(), fn (string $path) => str_contains($path, '/_tmp/imports/') && str_ends_with($path, '.csv')));
}

it('checks a file and writes nothing when it is only a trial, and writes every row when it is a commit', function () {
    $w = importWorld();
    $csv = importCsv(IMPORT_BASE, [
        importRow('IMP-1', 'Ann Lee', 'Ann@Example.TEST', 'SALES', 'DEV'),
        importRow('IMP-2', 'Bob Tran', null, 'north'),
        importRow('IMP-3'),
    ]);
    $before = importCount($w['tenant']);

    $accepted = importUpload($w, $csv, 'dry_run')->assertStatus(202);
    expect($accepted->json('data.status'))->toBe('PENDING')->and($accepted->json('data.mode'))->toBe('DRY_RUN');
    $trial = importShow($w, (string) $accepted->json('data.id'))->assertOk();

    expect($trial->json('data'))->toMatchArray(['status' => 'SUCCEEDED', 'mode' => 'DRY_RUN', 'total_rows' => 3, 'created_count' => 0, 'error_count' => 0, 'errors' => []])
        ->and(importCount($w['tenant']))->toBe($before);

    $done = importRun($w, $csv);

    expect($done->json('data'))->toMatchArray(['status' => 'SUCCEEDED', 'mode' => 'COMMIT', 'total_rows' => 3, 'created_count' => 3, 'error_count' => 0, 'created_by_user_id' => $w['user']])
        ->and($done->json('data.started_at'))->not->toBeNull()->and($done->json('data.finished_at'))->not->toBeNull()
        ->and(importCount($w['tenant']))->toBe($before + 3);

    $ann = importEmployee($w['tenant'], 'IMP-1');
    $bob = importEmployee($w['tenant'], 'IMP-2');
    expect($ann->email)->toBe('ann@example.test')
        ->and($ann->full_name)->toBe('Ann Lee')
        ->and($ann->phone)->toBe('0901234567')
        ->and($ann->joined_date?->toDateString())->toBe('2025-03-01')
        ->and($ann->status)->toBe('ACTIVE')
        ->and($ann->department_id)->toBe($w['dept']['SALES'])
        ->and($ann->position_id)->toBe($w['position'])
        // The code of a department is read in upper case, whatever the file says.
        ->and($bob->department_id)->toBe($w['dept']['NORTH'])->and($bob->position_id)->toBeNull()
        ->and(importEmployee($w['tenant'], 'IMP-3')->department_id)->toBeNull();
})->group('auth', 'tenant');

it('is one entry in the audit log, by the person who asked, for the whole import', function () {
    $w = importWorld();

    importRun($w, importCsv(IMPORT_BASE, [importRow('IMP-1'), importRow('IMP-2'), importRow('IMP-3')]));

    $entry = Fx::db()->table('audit_logs')->where('tenant_id', $w['tenant'])->where('action', 'employee.imported')->sole();
    $created = Fx::db()->table('audit_logs')->where('tenant_id', $w['tenant'])->where('action', 'employee.created')->count();

    expect($entry->actor_id)->toBe($w['user'])
        ->and($entry->resource_type)->toBe('import_job')
        ->and(json_decode((string) $entry->new_values, true))->toMatchArray(['created_count' => 3, 'total_rows' => 3, 'sensitive_groups' => []])
        // Not one entry for every employee.
        ->and($created)->toBe(0);
})->group('auth', 'tenant');

it('writes the confidential columns encrypted like any other write, and names only their groups in the audit log', function () {
    $w = importWorld(['employee.import' => 'TENANT', 'employee.create' => 'TENANT'] + IMPORT_SECRETS);
    $header = [...IMPORT_BASE, 'salary', 'salary_currency', 'contract_type', 'contract_start_date', 'contract_end_date', 'national_id', 'date_of_birth', 'address', 'bank_account'];
    $row = [...importRow('IMP-1'), '15000000', 'usd', 'PERMANENT', '2025-03-01', '', '079 201 003456', '1995-04-17', '12 Nguyen Hue', '9704221234567890'];

    $done = importRun($w, importCsv($header, [$row]));

    $employee = importEmployee($w['tenant'], 'IMP-1');
    $raw = (array) Fx::db()->table('employees')->where('employee_code', 'IMP-1')->first();
    $index = app(BlindIndex::class)->compute('employees.national_id', $w['tenant'], '079201003456');
    $entry = (string) Fx::db()->table('audit_logs')->where('action', 'employee.imported')->value('new_values');

    expect($done->json('data.status'))->toBe('SUCCEEDED')
        ->and($employee->salary)->toBe(['amount' => 15000000, 'currency' => 'USD'])
        ->and($employee->contract)->toBe(['type' => 'PERMANENT', 'start_date' => '2025-03-01'])
        ->and($employee->national_id)->toBe('079201003456')
        ->and($employee->date_of_birth)->toBe('1995-04-17')
        ->and($employee->address)->toBe('12 Nguyen Hue')
        ->and($employee->bank_account)->toBe('9704221234567890')
        ->and($raw['national_id_index'])->toBe($index)
        ->and(json_decode($entry, true)['sensitive_groups'])->toEqualCanonicalizing(['salary', 'contract', 'personal_data']);

    // What is stored is not what was in the file, and nothing that is read back shows it either.
    foreach (['15000000', '079201003456', '9704221234567890', 'Nguyen Hue'] as $value) {
        expect(json_encode($raw))->not->toContain($value);
    }
    foreach ([$entry, json_encode($done->json())] as $shown) {
        expect($shown)->not->toContain('15000000')->and($shown)->not->toContain('079201003456');
    }
})->group('auth', 'tenant', 'sec');

it('refuses the whole file, with the row, the column and the reason of each error and never a value, when a row is wrong', function (array $row, array $expected, ?Closure $prepare) {
    $w = importWorld();
    if ($prepare !== null) {
        $prepare($w);
    }
    $before = importCount($w['tenant']);

    $report = importRun($w, importCsv(IMPORT_BASE, [importRow('GOOD-1'), $row, importRow('GOOD-2')]));

    expect($report->json('data.status'))->toBe('FAILED')
        ->and($report->json('data.created_count'))->toBe(0)
        ->and($report->json('data.total_rows'))->toBe(3)
        ->and($report->json('data.errors'))->toBe([$expected])
        ->and($report->json('data.error_count'))->toBe(1)
        // The good rows were not written either.
        ->and(importCount($w['tenant']))->toBe($before)
        ->and(importHas($w['tenant'], 'GOOD-1'))->toBeFalse();
})->with([
    'no code' => [['', 'Jane', 'j@example.test', '', '', '', ''], ['row' => 3, 'column' => 'employee_code', 'code' => 'required'], null],
    'a code with a space inside' => [['A B', 'Jane', 'j@example.test', '', '', '', ''], ['row' => 3, 'column' => 'employee_code', 'code' => 'invalid_format'], null],
    'no name' => [['E-1', '', 'j@example.test', '', '', '', ''], ['row' => 3, 'column' => 'full_name', 'code' => 'required'], null],
    'a name that is too long' => [['E-1', str_repeat('x', 256), 'j@example.test', '', '', '', ''], ['row' => 3, 'column' => 'full_name', 'code' => 'too_long'], null],
    'an email that is not one' => [['E-1', 'Jane', 'not an email', '', '', '', ''], ['row' => 3, 'column' => 'email', 'code' => 'invalid_format'], null],
    'a date that is not one' => [['E-1', 'Jane', 'j@example.test', '', '2025-13-45', '', ''], ['row' => 3, 'column' => 'joined_date', 'code' => 'invalid_format'], null],
    'a department nobody has' => [['E-1', 'Jane', 'j@example.test', '', '', 'NOPE', ''], ['row' => 3, 'column' => 'department_code', 'code' => 'department_not_found'], null],
    'a position nobody has' => [['E-1', 'Jane', 'j@example.test', '', '', '', 'NOPE'], ['row' => 3, 'column' => 'position_code', 'code' => 'position_not_found'], null],
    'too few cells' => [['E-1', 'Jane'], ['row' => 3, 'column' => null, 'code' => 'wrong_cell_count'], null],
    'too many cells' => [['E-1', 'Jane', 'j@example.test', '', '', '', '', 'extra'], ['row' => 3, 'column' => null, 'code' => 'wrong_cell_count'], null],
    'a code that is taken' => [['E-hq', 'Jane', 'j@example.test', '', '', '', ''], ['row' => 3, 'column' => 'employee_code', 'code' => 'already_exists'], null],
    'an email that is taken, in another case' => [['E-1', 'Jane', 'TAKEN@Example.test', '', '', '', ''], ['row' => 3, 'column' => 'email', 'code' => 'already_exists'], fn (array $w) => Fx::db()->table('employees')->where('id', $w['emp']['E-hq'])->update(['email' => 'taken@example.test'])],
    'a code that is in the file twice' => [['GOOD-1', 'Jane', 'j@example.test', '', '', '', ''], ['row' => 3, 'column' => 'employee_code', 'code' => 'duplicate_in_file'], null],
    'an email that is in the file twice' => [['E-1', 'Jane', 'GOOD-1@EXAMPLE.test', '', '', '', ''], ['row' => 3, 'column' => 'email', 'code' => 'duplicate_in_file'], null],
]);

it('keeps the first 500 errors in the order of the file, counts all of them, and never shows a value of the file', function () {
    $w = importWorld();
    $rows = array_map(fn (int $n) => ["IMP-{$n}", 'Jane', "secret-value-{$n}", '', '', '', ''], range(1, 600));

    $report = importRun($w, importCsv(IMPORT_BASE, $rows));

    $errors = $report->json('data.errors');
    expect($report->json('data.status'))->toBe('FAILED')
        ->and($report->json('data.error_count'))->toBe(600)
        ->and($errors)->toHaveCount(500)
        ->and($errors[0])->toBe(['row' => 2, 'column' => 'email', 'code' => 'invalid_format'])
        ->and($errors[499])->toBe(['row' => 501, 'column' => 'email', 'code' => 'invalid_format'])
        ->and($report->getContent())->not->toContain('secret-value');
})->group('auth', 'tenant', 'sec');

it('gives a department to a row only where the person may create employees, a row with none needing the whole workspace', function () {
    $w = importWorld(['employee.import' => 'TENANT', 'employee.create' => 'DEPARTMENT'], 'E-sales1');
    $rows = [importRow('IMP-1', department: 'SALES'), importRow('IMP-2', department: 'NORTH'), importRow('IMP-3', department: 'HQ'), importRow('IMP-4', department: 'SUPPORT'), importRow('IMP-5')];

    $report = importRun($w, importCsv(IMPORT_BASE, $rows));

    expect($report->json('data.errors'))->toBe([
        ['row' => 4, 'column' => 'department_code', 'code' => 'department_out_of_scope'],
        ['row' => 5, 'column' => 'department_code', 'code' => 'department_out_of_scope'],
        ['row' => 6, 'column' => 'department_code', 'code' => 'department_out_of_scope'],
    ])->and(importHas($w['tenant'], 'IMP-1'))->toBeFalse();

    $ok = importRun($w, importCsv(IMPORT_BASE, [importRow('IMP-1', department: 'SALES'), importRow('IMP-2', department: 'NORTH')]));

    expect($ok->json('data.status'))->toBe('SUCCEEDED')->and(importEmployee($w['tenant'], 'IMP-2')->department_id)->toBe($w['dept']['NORTH']);
})->group('auth', 'tenant', 'sec');

it('refuses at once, with 403, a file with a confidential column that the person may not fill, and keeps nothing of it', function () {
    $w = importWorld(['employee.import' => 'TENANT', 'employee.create' => 'TENANT', 'employee.contract.update' => 'TENANT']);
    $header = [...IMPORT_BASE, 'salary', 'contract_type', 'contract_start_date', 'national_id'];

    $refused = importUpload($w, importCsv($header, [[...importRow('IMP-1'), '15000000', 'PERMANENT', '2025-03-01', '079201003456']]))->assertForbidden();

    expect($refused->json('error.code'))->toBe('import_columns_forbidden')
        ->and($refused->json('error.details.groups'))->toEqualCanonicalizing(['salary', 'personal_data'])
        ->and(Fx::db()->table('import_jobs')->where('tenant_id', $w['tenant'])->count())->toBe(0)
        ->and(importFiles())->toBe([])
        ->and($refused->getContent())->not->toContain('15000000');
})->group('auth', 'tenant', 'sec');

it('fills a confidential column only where employee.*.update covers the department of the row', function () {
    $w = importWorld(['employee.import' => 'TENANT', 'employee.create' => 'TENANT', 'employee.salary.update' => 'DEPARTMENT'], 'E-sales1');
    $header = [...IMPORT_BASE, 'salary'];

    $report = importRun($w, importCsv($header, [[...importRow('IMP-1', department: 'SALES'), '100'], [...importRow('IMP-2', department: 'HQ'), '100'], [...importRow('IMP-3', department: 'HQ'), '']]));

    expect($report->json('data.errors'))->toBe([['row' => 3, 'column' => 'salary', 'code' => 'column_not_permitted']]);
})->group('auth', 'tenant', 'sec');

it('tells what is wrong with a confidential column without showing it', function (array $row, array $expected) {
    $w = importWorld(['employee.import' => 'TENANT', 'employee.create' => 'TENANT'] + IMPORT_SECRETS);
    Fx::db()->table('employees')->where('id', $w['emp']['E-hq'])->update(['phone' => 'x']);
    TenantRun::as($w['tenant'], fn () => Employee::query()->whereKey($w['emp']['E-support'])->firstOrFail()->forceFill(['national_id' => '111111111'])->save());
    $header = [...IMPORT_BASE, 'salary', 'salary_currency', 'contract_type', 'contract_start_date', 'contract_end_date', 'national_id', 'date_of_birth'];

    $report = importRun($w, importCsv($header, [[...importRow('IMP-1'), ...$row]]));

    expect($report->json('data.errors'))->toBe([$expected]);
    expect($report->getContent())->not->toContain('111111111')->and($report->getContent())->not->toContain('zzz');
})->with([
    'a salary that is not a whole number' => [['zzz', '', '', '', '', '', ''], ['row' => 2, 'column' => 'salary', 'code' => 'invalid_format']],
    'a salary with a decimal' => [['1500.5', '', '', '', '', '', ''], ['row' => 2, 'column' => 'salary', 'code' => 'invalid_format']],
    'a currency and no salary' => [['', 'VND', '', '', '', '', ''], ['row' => 2, 'column' => 'salary', 'code' => 'required']],
    'a currency that is not one' => [['100', 'dong', '', '', '', '', ''], ['row' => 2, 'column' => 'salary_currency', 'code' => 'invalid_format']],
    'a contract with no start' => [['', '', 'PERMANENT', '', '', '', ''], ['row' => 2, 'column' => 'contract_start_date', 'code' => 'required']],
    'a contract with no type' => [['', '', '', '2025-03-01', '', '', ''], ['row' => 2, 'column' => 'contract_type', 'code' => 'required']],
    'a contract that ends before it starts' => [['', '', 'PERMANENT', '2025-03-01', '2024-01-01', '', ''], ['row' => 2, 'column' => 'contract_end_date', 'code' => 'out_of_range']],
    'an ID number that is not one' => [['', '', '', '', '', 'zzz', ''], ['row' => 2, 'column' => 'national_id', 'code' => 'invalid_format']],
    'an ID number that is taken' => [['', '', '', '', '', '111 111 111', ''], ['row' => 2, 'column' => 'national_id', 'code' => 'already_exists']],
    'a birthday in the future' => [['', '', '', '', '', '', '2999-01-01'], ['row' => 2, 'column' => 'date_of_birth', 'code' => 'out_of_range']],
])->group('auth', 'tenant', 'sec');

it('refuses an ID number that is in the file twice', function () {
    $w = importWorld(['employee.import' => 'TENANT', 'employee.create' => 'TENANT', 'employee.personal_data.update' => 'TENANT']);

    $report = importRun($w, importCsv([...IMPORT_BASE, 'national_id'], [[...importRow('IMP-1'), '079201003456'], [...importRow('IMP-2'), '079 201 003 456']]));

    expect($report->json('data.errors'))->toBe([['row' => 3, 'column' => 'national_id', 'code' => 'duplicate_in_file']]);
})->group('auth', 'tenant');

it('refuses a file that cannot be an import at once, with its own code, and keeps nothing of it', function (string $content, string $code, ?array $details) {
    $w = importWorld();

    $refused = importUpload($w, $content)->assertStatus(422);

    expect($refused->json('error.code'))->toBe($code)
        ->and($details === null || $refused->json('error.details') === $details)->toBeTrue()
        ->and(Fx::db()->table('import_jobs')->where('tenant_id', $w['tenant'])->count())->toBe(0)
        ->and(importFiles())->toBe([]);
})->with([
    'UTF-16' => ["\xFF\xFEe\0m\0p\0\n\0", 'csv_not_utf8', null],
    'Latin-1' => ["employee_code,full_name,email\nE-1,Jos\xE9,j@example.test\n", 'csv_not_utf8', null],
    'a binary file' => ["employee_code\0\x89PNG", 'csv_binary', null],
    'an empty file' => ['', 'csv_empty', null],
    'a header and no rows' => ["employee_code,full_name,email\n", 'csv_no_rows', null],
    'a column that is not known' => ["employee_code,full_name,email,nickname\nE-1,Jane,j@example.test,JJ\n", 'import_columns_unknown', ['columns' => ['nickname']]],
    'a column that is missing' => ["employee_code,full_name\nE-1,Jane\n", 'import_columns_missing', ['columns' => ['email']]],
    'a column twice' => ["employee_code,full_name,email,email\nE-1,Jane,j@example.test,j@example.test\n", 'csv_bad_header', null],
]);

it('refuses a file with more rows than the limit, and a file bigger than the limit', function () {
    $w = importWorld();
    config(['imports.max_rows' => 2]);

    $rows = importUpload($w, importCsv(IMPORT_BASE, [importRow('IMP-1'), importRow('IMP-2'), importRow('IMP-3')]))->assertStatus(422);
    expect($rows->json('error.code'))->toBe('csv_too_many_rows');

    config(['imports.max_rows' => 10000, 'imports.max_bytes' => 2000]);
    $big = importUpload($w, importCsv(IMPORT_BASE, array_map(fn (int $n) => importRow("IMP-{$n}"), range(1, 60))))->assertStatus(422);
    expect($big->json('error.code'))->toBe('validation_failed')->and($big->json('error.details.fields'))->toHaveKey('file')
        ->and(Fx::db()->table('import_jobs')->count())->toBe(0)->and(importFiles())->toBe([]);
})->group('auth', 'tenant');

it('answers 422 to a mode that is not one and to no file at all', function () {
    $w = importWorld();

    $mode = Http::upload(IMPORT_URI, $w['headers'], ['mode' => 'maybe'], importCsv(IMPORT_BASE, [importRow('IMP-1')]))->assertStatus(422);
    $none = Http::send('POST', IMPORT_URI, $w['headers'], ['mode' => 'commit'])->assertStatus(422);

    expect($mode->json('error.details.fields'))->toHaveKey('mode')->and($none->json('error.details.fields'))->toHaveKey('file');
})->group('auth', 'tenant');

it('is for people with employee.import who may also create employees, and for nobody else', function () {
    $csv = importCsv(IMPORT_BASE, [importRow('IMP-1')]);
    $w = importWorld(['employee.create' => 'TENANT']);
    $onlyImport = importWorld(['employee.import' => 'TENANT']);
    $secret = Fx::integrationToken($w['tenant'], 'ERP', null, 's3cret').'|s3cret';

    importUpload($w, $csv)->assertForbidden();
    importUpload($onlyImport, $csv)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    Http::upload(IMPORT_URI, ['Authorization' => 'Bearer '.$secret, 'X-Tenant-ID' => $w['tenant']], ['mode' => 'commit'], $csv)->assertForbidden();
    Http::upload(IMPORT_URI, ['X-Tenant-ID' => $w['tenant']], ['mode' => 'commit'], $csv)->assertUnauthorized();

    expect(Fx::db()->table('import_jobs')->count())->toBe(0)->and(importFiles())->toBe([]);
})->group('auth', 'tenant', 'sec');

it('has one import at a time in a workspace, and lets another workspace import meanwhile', function () {
    $a = importWorld();
    $b = importWorld();
    $csv = importCsv(IMPORT_BASE, [importRow('IMP-1')]);
    $running = Fx::importJob($a['tenant'], 'RUNNING');

    $refused = importUpload($a, $csv)->assertStatus(409);

    expect($refused->json('error.code'))->toBe('import_in_progress')
        ->and(importFiles())->toBe([])
        ->and(importRun($b, $csv)->json('data.status'))->toBe('SUCCEEDED');

    Fx::db()->table('import_jobs')->where('id', $running)->update(['status' => 'SUCCEEDED', 'finished_at' => now()]);

    expect(importRun($a, $csv)->json('data.status'))->toBe('SUCCEEDED');
})->group('auth', 'tenant');

/**
 * An import row and its file, put there as an upload would, for the cases that do not go through the upload.
 *
 * @param  array{tenant: string, headers: array<string, string>, user: string}  $world
 */
function importManual(array $world, string $content, string $status = 'PENDING', ?string $actor = null, string $mode = 'COMMIT'): string
{
    $path = 'imports/'.Str::uuid().'.csv';
    TenantRun::as($world['tenant'], fn () => app(TenantStorage::class)->putTemporary($path, $content));
    $id = Fx::importJob($world['tenant'], $status, $mode, $actor ?? $world['user']);
    Fx::db()->table('import_jobs')->where('id', $id)->update(['file_path' => $path]);

    return $id;
}

it('ends an import that was lost, and deletes its file, when the next one is asked for', function () {
    $w = importWorld();
    $lost = importManual($w, importCsv(IMPORT_BASE, [importRow('OLD-1')]), 'RUNNING');
    Fx::db()->table('import_jobs')->where('id', $lost)->update(['updated_at' => now()->subHours(2)]);
    $oldFile = importFiles();
    expect($oldFile)->toHaveCount(1);

    $done = importRun($w, importCsv(IMPORT_BASE, [importRow('IMP-1')]));

    $old = Fx::db()->table('import_jobs')->where('id', $lost)->sole();
    expect($done->json('data.status'))->toBe('SUCCEEDED')
        ->and($old->status)->toBe('FAILED')->and($old->file_path)->toBeNull()->and($old->finished_at)->not->toBeNull()
        ->and(json_decode((string) $old->errors, true))->toEqual([['row' => 0, 'column' => null, 'code' => 'timed_out']])
        ->and(importFiles())->toBe([]);
})->group('auth', 'tenant');

it('leaves an import that is only a little old alone: it may still be running', function () {
    $w = importWorld();
    $young = importManual($w, importCsv(IMPORT_BASE, [importRow('OLD-1')]), 'RUNNING');

    importUpload($w, importCsv(IMPORT_BASE, [importRow('IMP-1')]))->assertStatus(409);

    expect(Fx::db()->table('import_jobs')->where('id', $young)->value('status'))->toBe('RUNNING');
})->group('auth', 'tenant');

it('deletes the file and ends the import in every case: a trial, a commit, a file with errors', function (string $mode, array $rows) {
    $w = importWorld();

    $report = importRun($w, importCsv(IMPORT_BASE, $rows), $mode);

    $row = Fx::db()->table('import_jobs')->where('tenant_id', $w['tenant'])->sole();
    expect($report->json('data.status'))->toBeIn(['SUCCEEDED', 'FAILED'])
        ->and($row->file_path)->toBeNull()->and($row->finished_at)->not->toBeNull()
        ->and(importFiles())->toBe([]);
})->with([
    'a trial' => ['dry_run', [['IMP-1', 'Jane', 'j@example.test', '', '', '', '']]],
    'a commit' => ['commit', [['IMP-1', 'Jane', 'j@example.test', '', '', '', '']]],
    'a file with errors' => ['commit', [['IMP-1', 'Jane', 'nope', '', '', '', '']]],
])->group('auth', 'tenant', 'sec');

it('rolls the whole write back, ends the import as failed and frees the workspace, when something unexpected goes wrong', function () {
    $w = importWorld();
    $real = app(AuditLogger::class);
    app()->instance(AuditLogger::class, new class($real) implements AuditLogger
    {
        public function __construct(private readonly AuditLogger $inner) {}

        public function record(string $action, ?string $resourceType = null, ?string $resourceId = null, array $oldValues = [], array $newValues = [], ?string $connection = null, ?string $actorId = null): void
        {
            if ($action === 'employee.imported') {
                throw new RuntimeException('the audit log is down');
            }
            $this->inner->record($action, $resourceType, $resourceId, $oldValues, $newValues, $connection, $actorId);
        }
    });
    $before = importCount($w['tenant']);

    $report = importRun($w, importCsv(IMPORT_BASE, [importRow('IMP-1'), importRow('IMP-2')]));

    expect($report->json('data.status'))->toBe('FAILED')
        ->and($report->json('data.errors'))->toBe([['row' => 0, 'column' => null, 'code' => 'unexpected_error']])
        // The employees that were already written in the transaction are gone with it.
        ->and(importCount($w['tenant']))->toBe($before)
        ->and(importFiles())->toBe([])
        ->and($report->getContent())->not->toContain('audit log is down');

    app()->instance(AuditLogger::class, $real);
    expect(importRun($w, importCsv(IMPORT_BASE, [importRow('IMP-1')]))->json('data.status'))->toBe('SUCCEEDED');
})->group('auth', 'tenant', 'sec');

it('ends an import that the worker could not finish, from the hook of the job, and deletes its file', function () {
    $w = importWorld();
    $id = importManual($w, importCsv(IMPORT_BASE, [importRow('IMP-1')]), 'RUNNING');

    TenantRun::as($w['tenant'], fn () => (new ImportEmployees($id))->failed(new RuntimeException('killed')));

    $row = Fx::db()->table('import_jobs')->where('id', $id)->sole();
    expect($row->status)->toBe('FAILED')->and($row->file_path)->toBeNull()->and($row->finished_at)->not->toBeNull()
        ->and(json_decode((string) $row->errors, true))->toEqual([['row' => 0, 'column' => null, 'code' => 'interrupted']])
        ->and(importFiles())->toBe([]);

    // An import that has ended is not ended again: nothing of it changes.
    TenantRun::as($w['tenant'], fn () => (new ImportEmployees($id))->failed(new RuntimeException('again')));
    expect(Fx::db()->table('import_jobs')->where('id', $id)->sole())->toEqual($row);
})->group('auth', 'tenant');

it('asks again, when the worker runs, whether the person may still import, and ends the import when it cannot read its file', function () {
    $w = importWorld();
    $csv = importCsv(IMPORT_BASE, [importRow('IMP-1')]);
    $stranger = (string) ScopeFixtures::person($w['tenant'], null, [])->id;
    $run = fn (string $id) => TenantRun::as($w['tenant'], fn () => app(RunEmployeeImport::class)->run($id));
    $after = fn (string $id) => Fx::db()->table('import_jobs')->where('id', $id)->sole();

    // (A workspace has one import that has not ended: the second is made once the first has been dealt with.)
    $nobody = importManual($w, $csv, actor: $stranger);
    $run($nobody);
    $afterNobody = $after($nobody);

    $missing = importManual($w, $csv);
    TenantRun::as($w['tenant'], fn () => app(TenantStorage::class)->deleteTemporary((string) Fx::db()->table('import_jobs')->where('id', $missing)->value('file_path')));
    $run($missing);
    $afterMissing = $after($missing);

    expect($afterNobody->status)->toBe('FAILED')->and(json_decode((string) $afterNobody->errors, true))->toEqual([['row' => 0, 'column' => null, 'code' => 'forbidden']])
        ->and($afterMissing->status)->toBe('FAILED')->and(json_decode((string) $afterMissing->errors, true))->toEqual([['row' => 0, 'column' => null, 'code' => 'file_missing']])
        ->and(importHas($w['tenant'], 'IMP-1'))->toBeFalse()
        ->and(importFiles())->toBe([]);

    // An import that is not waiting any more is left as it is.
    $ended = importManual($w, $csv, 'SUCCEEDED');
    TenantRun::as($w['tenant'], fn () => app(RunEmployeeImport::class)->run($ended));
    expect(Fx::db()->table('import_jobs')->where('id', $ended)->value('status'))->toBe('SUCCEEDED')->and(importHas($w['tenant'], 'IMP-1'))->toBeFalse();
})->group('auth', 'tenant', 'sec');

it('takes the codes and emails of another workspace to be nobody\'s, and writes only to its own', function () {
    $a = importWorld();
    $b = importWorld();
    Fx::employee($b['tenant'], 'IMP-1');
    Fx::db()->table('employees')->where('tenant_id', $b['tenant'])->where('employee_code', 'IMP-1')->update(['email' => 'imp-1@example.test']);
    $others = importCount($b['tenant']);

    $report = importRun($a, importCsv(IMPORT_BASE, [importRow('IMP-1', department: 'SALES')]));

    expect($report->json('data.status'))->toBe('SUCCEEDED')
        ->and(Fx::db()->table('employees')->where('employee_code', 'IMP-1')->pluck('tenant_id')->sort()->values()->all())->toBe(collect([$a['tenant'], $b['tenant']])->sort()->values()->all())
        ->and(importCount($b['tenant']))->toBe($others)
        // The imports of one workspace are not seen from another.
        ->and(importShow($b, (string) $report->json('data.id'))->assertNotFound()->json('error.code'))->toBe('not_found');
})->group('auth', 'tenant', 'sec');

it('shows an import to people who may import, with the same fields whatever its state', function () {
    $w = importWorld();
    $report = importRun($w, importCsv(IMPORT_BASE, [importRow('IMP-1')]));
    $viewer = ['Authorization' => 'Bearer '.ScopeFixtures::token(ScopeFixtures::person($w['tenant'], null, ['employee.view' => 'TENANT'])), 'X-Tenant-ID' => $w['tenant']];

    expect(array_keys($report->json('data')))->toBe(['id', 'mode', 'status', 'total_rows', 'created_count', 'error_count', 'errors', 'created_by_user_id', 'started_at', 'finished_at', 'created_at']);

    Http::send('GET', IMPORT_URI.'/'.$report->json('data.id'), $viewer)->assertForbidden();
    Http::send('GET', IMPORT_URI.'/'.$report->json('data.id'), ['X-Tenant-ID' => $w['tenant']])->assertUnauthorized();
    importShow($w, (string) Str::uuid())->assertNotFound();
})->group('auth', 'tenant', 'sec');

it('checks a code that is taken wherever it is in a long file, in chunks', function () {
    $w = importWorld();
    Fx::employee($w['tenant'], 'IMP-1100');
    Fx::employee($w['tenant'], 'IMP-1201');
    Fx::db()->table('employees')->where('employee_code', 'IMP-1201')->update(['email' => 'taken-late@example.test']);
    $rows = array_map(fn (int $n) => importRow("IMP-{$n}", email: $n === 1300 ? 'taken-late@example.test' : null), range(1, 1300));

    $report = importRun($w, importCsv(IMPORT_BASE, $rows));

    expect($report->json('data.errors'))->toBe([
        ['row' => 1101, 'column' => 'employee_code', 'code' => 'already_exists'],
        ['row' => 1202, 'column' => 'employee_code', 'code' => 'already_exists'],
        ['row' => 1301, 'column' => 'email', 'code' => 'already_exists'],
    ]);
})->group('auth', 'tenant');

it('checks a code that is only digits against the codes that exist', function () {
    $w = importWorld();
    Fx::employee($w['tenant'], '1001');

    $report = importRun($w, importCsv(IMPORT_BASE, [importRow('1001'), importRow('1002')]));

    expect($report->json('data.status'))->toBe('FAILED')
        ->and($report->json('data.errors'))->toBe([['row' => 2, 'column' => 'employee_code', 'code' => 'already_exists']]);

    $ok = importRun($w, importCsv(IMPORT_BASE, [importRow('1002'), importRow('1003')]));
    expect($ok->json('data.status'))->toBe('SUCCEEDED');
})->group('auth', 'tenant');

it('keeps what is in the file as it is, a formula too, and reads a file with or without a byte order mark and with any line ends', function () {
    $w = importWorld();
    // Written by hand: the writer of this project would put a quote in front of the formula, and this is what a person's file has.
    $formula = "employee_code,full_name,email\nIMP-1,=1+1,imp-1@example.test\n";

    expect(importRun($w, $formula)->json('data.status'))->toBe('SUCCEEDED')
        ->and(importEmployee($w['tenant'], 'IMP-1')->full_name)->toBe('=1+1');

    $padded = importCsv(IMPORT_BASE, [['  IMP-2  ', '  Jane  ', '  J@Example.test ', '', '', ' sales ', '']]);
    expect(importRun($w, $padded)->json('data.status'))->toBe('SUCCEEDED')
        ->and(importEmployee($w['tenant'], 'IMP-2')->email)->toBe('j@example.test')
        ->and(importEmployee($w['tenant'], 'IMP-2')->full_name)->toBe('Jane')
        ->and(importEmployee($w['tenant'], 'IMP-2')->department_id)->toBe($w['dept']['SALES']);
})->group('auth', 'tenant');

it('imports ten thousand rows in one transaction with a few hundred queries, not tens of thousands', function () {
    $w = importWorld(['employee.import' => 'TENANT', 'employee.create' => 'TENANT'] + IMPORT_SECRETS);
    $header = [...IMPORT_BASE, 'salary', 'national_id'];
    $rows = array_map(fn (int $n) => [...importRow("BIG-{$n}", "Employee {$n}", department: $n % 2 === 0 ? 'SALES' : 'NORTH', position: 'DEV'), (string) (10000000 + $n), sprintf('%012d', 100000000000 + $n)], range(1, 10000));
    $csv = importCsv($header, $rows);

    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    $started = microtime(true);
    $report = importRun($w, $csv);
    $seconds = microtime(true) - $started;

    expect($report->json('data.status'))->toBe('SUCCEEDED')
        ->and($report->json('data.created_count'))->toBe(10000)
        ->and(Fx::db()->table('employees')->where('tenant_id', $w['tenant'])->where('employee_code', 'like', 'BIG-%')->count())->toBe(10000)
        ->and($queries)->toBeLessThan(300)
        ->and($seconds)->toBeLessThan(90)
        ->and(Fx::db()->table('audit_logs')->where('action', 'employee.imported')->count())->toBe(1)
        ->and(importFiles())->toBe([]);
})->group('auth', 'tenant', 'perf');

/**
 * A position registry that does something just before it answers what is live, which is what the import asks after the file
 * was checked and before it is written: whatever happens in that gap happens here.
 */
function importRegistryWithGap(Closure $gap, bool $dropDepartments = false): void
{
    $positions = app(PositionRegistry::class);
    $departments = app(DepartmentRegistry::class);

    app()->instance(PositionRegistry::class, new class($positions, $gap) implements PositionRegistry
    {
        public function __construct(private readonly PositionRegistry $inner, private readonly Closure $gap) {}

        public function isLiveUnderLock(string $positionId): bool
        {
            return $this->inner->isLiveUnderLock($positionId);
        }

        public function idsByCodes(array $codes): array
        {
            return $this->inner->idsByCodes($codes);
        }

        public function codesByIds(array $ids): array
        {
            return $this->inner->codesByIds($ids);
        }

        public function liveIdsUnderLock(array $ids): array
        {
            ($this->gap)();

            return $this->inner->liveIdsUnderLock($ids);
        }
    });

    if ($dropDepartments) {
        app()->instance(DepartmentRegistry::class, new class($departments) implements DepartmentRegistry
        {
            public function __construct(private readonly DepartmentRegistry $inner) {}

            public function isLiveUnderLock(string $departmentId): bool
            {
                return $this->inner->isLiveUnderLock($departmentId);
            }

            public function idsByCodes(array $codes): array
            {
                return $this->inner->idsByCodes($codes);
            }

            public function codesByIds(array $ids): array
            {
                return $this->inner->codesByIds($ids);
            }

            public function liveIdsUnderLock(array $ids): array
            {
                // As if the departments had been deleted between the check and the write.
                return [];
            }
        });
    }
}

it('writes nothing, and says which rows, when a department that rows use is deleted between the check and the write', function () {
    $w = importWorld();
    importRegistryWithGap(fn () => null, dropDepartments: true);

    $report = importRun($w, importCsv(IMPORT_BASE, [importRow('IMP-1', department: 'SALES'), importRow('IMP-2'), importRow('IMP-3', department: 'SALES')]));

    expect($report->json('data.status'))->toBe('FAILED')
        ->and($report->json('data.errors'))->toBe([
            ['row' => 2, 'column' => 'department_code', 'code' => 'department_not_found'],
            ['row' => 4, 'column' => 'department_code', 'code' => 'department_not_found'],
        ])
        ->and(importHas($w['tenant'], 'IMP-2'))->toBeFalse()
        ->and(importFiles())->toBe([]);
})->group('auth', 'tenant', 'sec');

it('writes nothing, and ends the import, when a code is taken by somebody else between the check and the write', function () {
    $w = importWorld();
    importRegistryWithGap(function () use ($w) {
        // Another request creates an employee with the code of the second row, committed before the import writes.
        Fx::employee($w['tenant'], 'IMP-2');
    });
    $before = importCount($w['tenant']);

    $report = importRun($w, importCsv(IMPORT_BASE, [importRow('IMP-1'), importRow('IMP-2'), importRow('IMP-3')]));

    expect($report->json('data.status'))->toBe('FAILED')
        ->and($report->json('data.errors'))->toBe([['row' => 0, 'column' => 'employee_code', 'code' => 'already_exists']])
        // The employee of the other request is there; none of the rows of the file is.
        ->and(importCount($w['tenant']))->toBe($before + 1)
        ->and(importHas($w['tenant'], 'IMP-1'))->toBeFalse()
        ->and(importHas($w['tenant'], 'IMP-3'))->toBeFalse()
        ->and(importFiles())->toBe([])
        ->and(Fx::db()->table('import_jobs')->where('tenant_id', $w['tenant'])->sole()->file_path)->toBeNull();
})->group('auth', 'tenant', 'sec');

it('puts the errors in the order of the file, whichever check found them first', function () {
    $w = importWorld();
    // The first row is wrong in a way that is found last (a code that is taken), the second in a way that is found first.
    $report = importRun($w, importCsv(IMPORT_BASE, [importRow('E-hq'), importRow('IMP-9', 'Jane', 'not an email'), importRow('IMP-8', department: 'NOPE')]));

    expect($report->json('data.errors'))->toBe([
        ['row' => 2, 'column' => 'employee_code', 'code' => 'already_exists'],
        ['row' => 3, 'column' => 'email', 'code' => 'invalid_format'],
        ['row' => 4, 'column' => 'department_code', 'code' => 'department_not_found'],
    ]);
})->group('auth', 'tenant');
