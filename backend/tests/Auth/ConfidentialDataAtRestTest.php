<?php

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Support\Csv\CsvWriter;
use Tests\Support\DatabaseScan;
use Tests\Support\Employees;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;
use Tests\Support\ThrowawayDisk;

beforeEach(fn () => ThrowawayDisk::create());
afterEach(fn () => ThrowawayDisk::destroy());

// Task P2-12, step 12.4: somebody who can read the whole database (a leaked dump, a SQL injection that got through, an
// operator) finds no confidential value of an employee in the clear, wherever the application put it.

const AT_REST_SECRETS = [
    'salary' => '987654321',
    'national id' => '079312345678',
    'date of birth' => '1991-02-03',
    'address' => 'Marker Street 77',
    'bank account' => '9704998877665544',
    'contract date' => '2031-04-05',
];

/**
 * A CSV file (UTF-8 with a byte order mark) of one header and the given rows.
 *
 * @param  list<string>  $header
 * @param  list<list<string>>  $rows
 */
function atRestCsv(array $header, array $rows): string
{
    $stream = fopen('php://memory', 'r+') ?: throw new RuntimeException('No stream.');
    $writer = new CsvWriter($stream, true);
    $writer->write($header);
    foreach ($rows as $row) {
        $writer->write($row);
    }
    rewind($stream);
    $content = (string) stream_get_contents($stream);
    fclose($stream);

    return $content;
}

it('keeps every confidential value of an employee out of the database in the clear, through create, change, import and export', function () {
    // The same person creates, changes, imports and exports; the e-mail is stored as it is (Internal), so the scan has to find it.
    [$tenant, $token] = Employees::person(Employees::ALL_GRANTS + ['employee.import' => 'TENANT', 'employee.export' => 'TENANT']);
    $body = [
        'employee_code' => 'E-REST', 'email' => 'at-rest-control@example.test',
        'salary' => ['amount' => (int) AT_REST_SECRETS['salary'], 'currency' => 'VND'],
        'contract' => ['type' => 'PERMANENT', 'start_date' => AT_REST_SECRETS['contract date'], 'end_date' => null],
        'national_id' => AT_REST_SECRETS['national id'], 'date_of_birth' => AT_REST_SECRETS['date of birth'],
        'address' => AT_REST_SECRETS['address'], 'bank_account' => AT_REST_SECRETS['bank account'],
    ];
    $id = Employees::create($token, $tenant, $body);

    // A scan that finds nothing proves nothing unless it finds what is there.
    expect(DatabaseScan::hits('at-rest-control@example.test'))->toContain('employees.email');

    // The values are really there for the person who may see them: it is the storage that hides them.
    $shown = Employees::call($token, $tenant, 'GET', Employees::URI.'/'.$id)->assertOk();
    expect($shown->json('data.national_id'))->toBe(AT_REST_SECRETS['national id'])
        ->and($shown->json('data.salary.amount'))->toBe((int) AT_REST_SECRETS['salary']);

    // A change writes the new values the same way, and the audit entry of it names the fields, not the values.
    Employees::call($token, $tenant, 'PATCH', Employees::URI.'/'.$id, ['address' => 'Marker Street 78', 'bank_account' => '9704998877665545'])->assertOk();
    Employees::call($token, $tenant, 'GET', Employees::URI.'/export')->assertOk();

    // An import brings its own values, once as a trial and once for real.
    $header = ['employee_code', 'full_name', 'email', 'phone', 'joined_date', 'department_code', 'position_code', 'salary', 'salary_currency', 'contract_type', 'contract_start_date', 'contract_end_date', 'national_id', 'date_of_birth'];
    $row = ['E-REST-IMP', 'Imported Person', 'at-rest-imported@example.test', '0901234567', '2025-03-01', '', '', '987654322', 'VND', 'PERMANENT', '2032-05-06', '', '079312345679', '1992-03-04'];
    $headers = ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant];
    foreach (['dry_run', 'commit'] as $mode) {
        $accepted = Http::upload('/api/v1/employees/imports', $headers, ['mode' => $mode], atRestCsv($header, [$row]))->assertStatus(202);
        $done = Http::send('GET', '/api/v1/employees/imports/'.$accepted->json('data.id'), $headers)->assertOk();
        expect($done->json('data.status'))->toBe('SUCCEEDED');
    }
    expect(array_values(array_filter(ThrowawayDisk::tree(), fn (string $path) => str_contains($path, '/_tmp/imports/') && str_ends_with($path, '.csv'))))->toBe([]);

    $leaked = [];
    $secrets = [
        ...AT_REST_SECRETS, 'the changed address' => 'Marker Street 78', 'the changed bank account' => '9704998877665545',
        'the imported salary' => '987654322', 'the imported national id' => '079312345679', 'the imported date of birth' => '1992-03-04', 'the imported contract date' => '2032-05-06',
    ];
    foreach ($secrets as $name => $value) {
        $leaked[$name] = DatabaseScan::hits($value);
    }
    expect(array_filter($leaked))->toBe([]);

    // The ciphertext is what is stored, in the columns that hold these values.
    $row = (array) Fx::db()->table('employees')->where('id', $id)->first();
    foreach (['salary', 'contract', 'national_id', 'date_of_birth', 'address', 'bank_account'] as $column) {
        expect($row[$column])->toStartWith('v1:');
    }
})->group('auth', 'tenant', 'sec');

it('does not show an employee whose stored ciphertext was changed, and does not hide the others', function () {
    [$tenant, $token] = Employees::person();
    $good = Employees::create($token, $tenant, ['employee_code' => 'E-GOOD', 'email' => 'good@example.test']);
    $broken = Employees::create($token, $tenant, ['employee_code' => 'E-BROKEN', 'email' => 'broken@example.test', 'national_id' => '555666777']);
    $other = (string) Fx::db()->table('employees')->where('id', $good)->value('national_id');

    // The ciphertext of another column put where the salary goes, and a payload with one byte changed.
    foreach ([$other, substr($other, 0, -2).(str_ends_with($other, 'A') ? 'B' : 'A').'=', 'v1:not-a-payload'] as $forged) {
        Fx::db()->table('employees')->where('id', $broken)->update(['salary' => $forged]);

        $response = Employees::call($token, $tenant, 'GET', Employees::URI.'/'.$broken);

        expect($response->getStatusCode())->toBe(500)
            ->and(Employees::foundIn((string) $response->getContent(), ['555666777', $other, $forged]))->toBe([])
            ->and($response->json('error.code'))->not->toBeNull();
        Employees::call($token, $tenant, 'GET', Employees::URI.'/'.$good)->assertOk();
    }
})->group('auth', 'tenant', 'sec');

it('keeps the blind index of an identity number from telling whose it is: the same number in two workspaces gives two indexes', function () {
    [$one, $tokenOne] = Employees::person();
    [$two, $tokenTwo] = Employees::person();

    $a = Employees::create($tokenOne, $one, ['employee_code' => 'E-A', 'email' => 'a@example.test', 'national_id' => '123456789']);
    $b = Employees::create($tokenTwo, $two, ['employee_code' => 'E-B', 'email' => 'b@example.test', 'national_id' => '123456789']);

    $indexA = Fx::db()->table('employees')->where('id', $a)->value('national_id_index');
    $indexB = Fx::db()->table('employees')->where('id', $b)->value('national_id_index');

    expect($indexA)->not->toBe($indexB)
        ->and($indexA)->not->toContain('123456789')
        ->and($indexA)->not->toContain(hash('sha256', '123456789'))
        ->and(TenantRun::as($one, fn () => Employee::query()->whereKey($a)->firstOrFail()->national_id))->toBe('123456789');
})->group('auth', 'tenant', 'sec');
