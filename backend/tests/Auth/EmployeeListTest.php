<?php

use App\Shared\Security\Hashing\BlindIndex;
use Tests\Support\Employees;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P2-03, step 6: search and filters of the employee list. Every filter only narrows what the scope of employee.view
// reaches; the one on the national id also needs employee.personal_data.view, at a scope that reaches the employee.

/**
 * The codes of the employees a list returns.
 *
 * @return list<string>
 */
function listedCodes(string $token, string $tenant, string $query): array
{
    $rows = Employees::call($token, $tenant, 'GET', Employees::URI.'?per_page=100&sort=employee_code&'.$query)->assertOk()->json('data');

    return array_values(array_map(fn (array $row): string => $row['employee_code'], $rows));
}

/**
 * @param  array<string, mixed>  $fields
 */
function seedEmployee(string $token, string $tenant, string $code, array $fields = []): string
{
    return Employees::create($token, $tenant, ['employee_code' => $code, 'email' => strtolower($code).'@example.test', 'national_id' => null, ...$fields]);
}

it('searches names, codes and emails without regard to case', function () {
    [$tenant, $token] = Employees::person();
    seedEmployee($token, $tenant, 'A-1', ['full_name' => 'Nguyen Van An']);
    seedEmployee($token, $tenant, 'B-2', ['full_name' => 'Tran Thi Binh', 'email' => 'binh.tran@corp.test']);
    seedEmployee($token, $tenant, 'C-3', ['full_name' => 'Le Van Cuong']);

    expect(listedCodes($token, $tenant, 'filter[q]=VAN'))->toBe(['A-1', 'C-3'])
        ->and(listedCodes($token, $tenant, 'filter[q]=b-2'))->toBe(['B-2'])
        ->and(listedCodes($token, $tenant, 'filter[q]=CORP.test'))->toBe(['B-2'])
        ->and(listedCodes($token, $tenant, 'filter[q]=nobody'))->toBe([]);
})->group('auth', 'tenant');

it('takes the wildcards of a search as plain characters [RF3]', function (string $needle, array $expected) {
    [$tenant, $token] = Employees::person();
    seedEmployee($token, $tenant, 'P-1', ['full_name' => 'Discount 100% club']);
    seedEmployee($token, $tenant, 'U-2', ['full_name' => 'Under_score person']);
    seedEmployee($token, $tenant, 'S-3', ['full_name' => 'Back'.chr(92).'slash person']);
    seedEmployee($token, $tenant, 'N-4', ['full_name' => 'Plain person']);

    expect(listedCodes($token, $tenant, 'filter[q]='.rawurlencode($needle)))->toBe($expected);
})->group('auth', 'tenant', 'sec')->with([
    'percent' => ['%', ['P-1']],
    'underscore' => ['_', ['U-2']],
    'backslash' => [chr(92), ['S-3']],
    'percent in the middle matches nothing else' => ['t%c', []],
    'two underscores do not stand for any two characters' => ['__', []],
]);

it('refuses a search that is too long or is not a text', function (string $query) {
    [$tenant, $token] = Employees::person();

    Employees::call($token, $tenant, 'GET', Employees::URI.'?'.$query)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->group('auth', 'tenant')->with([
    'too long' => ['filter[q]='.'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
    'a list' => ['filter[q][]=a'],
    'position not a uuid' => ['filter[position_id]=DEV'],
    'unknown filter' => ['filter[salary]=1'],
]);

it('filters by position, and together with the other filters, and counts what is left', function () {
    [$tenant, $token] = Employees::person();
    $dev = Fx::position($tenant, 'DEV');
    $ops = Fx::position($tenant, 'OPS');
    $eng = Fx::department($tenant, 'ENG');
    seedEmployee($token, $tenant, 'A-1', ['position_id' => $dev, 'department_id' => $eng]);
    seedEmployee($token, $tenant, 'B-2', ['position_id' => $dev]);
    seedEmployee($token, $tenant, 'C-3', ['position_id' => $ops, 'department_id' => $eng]);

    $response = Employees::call($token, $tenant, 'GET', Employees::URI.'?filter[position_id]='.$dev.'&filter[department_id]='.$eng)->assertOk();

    expect(listedCodes($token, $tenant, 'filter[position_id]='.$dev))->toBe(['A-1', 'B-2'])
        ->and($response->json('data.*.employee_code'))->toBe(['A-1'])
        ->and($response->json('meta.total'))->toBe(1);
})->group('auth', 'tenant');

it('never searches beyond the scope of employee.view', function () {
    $world = ScopeFixtures::world();
    [, $admin] = Employees::person(null, $world['tenant']);
    seedEmployee($admin, $world['tenant'], 'Q-IN', ['full_name' => 'Quang inside', 'department_id' => $world['dept']['SALES']]);
    seedEmployee($admin, $world['tenant'], 'Q-OUT', ['full_name' => 'Quang outside', 'department_id' => $world['dept']['SUPPORT']]);
    [, $token] = Employees::person(['employee.view' => 'DEPARTMENT'], $world['tenant'], $world['emp']['E-sales1']);

    $response = Employees::call($token, $world['tenant'], 'GET', Employees::URI.'?filter[q]=Quang')->assertOk();

    expect($response->json('data.*.employee_code'))->toBe(['Q-IN'])
        ->and($response->json('meta.total'))->toBe(1);
})->group('auth', 'tenant', 'sec');

it('finds an employee by national id in whatever form it is written', function () {
    [$tenant, $token] = Employees::person();
    seedEmployee($token, $tenant, 'A-1', ['national_id' => '079201003456']);
    seedEmployee($token, $tenant, 'B-2', ['national_id' => '123456789']);
    seedEmployee($token, $tenant, 'C-3');

    expect(listedCodes($token, $tenant, 'filter[national_id]=079201003456'))->toBe(['A-1'])
        ->and(listedCodes($token, $tenant, 'filter[national_id]='.rawurlencode('079 201.003-456')))->toBe(['A-1'])
        ->and(listedCodes($token, $tenant, 'filter[national_id]=123456789'))->toBe(['B-2'])
        ->and(listedCodes($token, $tenant, 'filter[national_id]=999999999'))->toBe([]);
})->group('auth', 'tenant');

it('does not find the national id of another workspace', function () {
    [$mine, $myToken] = Employees::person();
    [$theirs, $theirToken] = Employees::person();
    seedEmployee($theirToken, $theirs, 'T-1', ['national_id' => '079201003456']);

    expect(listedCodes($myToken, $mine, 'filter[national_id]=079201003456'))->toBe([]);
})->group('auth', 'tenant', 'sec');

it('refuses to search by national id without employee.personal_data.view, and a bad id', function () {
    [$tenant, $admin] = Employees::person();
    seedEmployee($admin, $tenant, 'A-1', ['national_id' => '079201003456']);
    [, $plain] = Employees::person(['employee.view' => 'TENANT'], $tenant);

    Employees::call($plain, $tenant, 'GET', Employees::URI.'?filter[national_id]=079201003456')->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    Employees::call($admin, $tenant, 'GET', Employees::URI.'?filter[national_id]=12345')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    Employees::call($admin, $tenant, 'GET', Employees::URI.'?filter[national_id][]=079201003456')->assertStatus(422);
})->group('auth', 'tenant', 'sec');

it('answers the same to a national id of someone the personal data scope does not reach as to one nobody has', function () {
    $world = ScopeFixtures::world();
    [, $admin] = Employees::person(null, $world['tenant']);
    seedEmployee($admin, $world['tenant'], 'IN', ['national_id' => '111111111', 'department_id' => $world['dept']['SALES']]);
    seedEmployee($admin, $world['tenant'], 'OUT', ['national_id' => '222222222', 'department_id' => $world['dept']['SUPPORT']]);
    // Sees every employee, but personal data only in their own department: a search by id must not tell more.
    [, $token] = Employees::person(['employee.view' => 'TENANT', 'employee.personal_data.view' => 'DEPARTMENT'], $world['tenant'], $world['emp']['E-sales1']);

    $reached = Employees::call($token, $world['tenant'], 'GET', Employees::URI.'?filter[national_id]=111111111')->assertOk();
    $outside = Employees::call($token, $world['tenant'], 'GET', Employees::URI.'?filter[national_id]=222222222')->assertOk();
    $nobody = Employees::call($token, $world['tenant'], 'GET', Employees::URI.'?filter[national_id]=333333333')->assertOk();

    expect($reached->json('data.*.employee_code'))->toBe(['IN'])
        ->and($outside->json('data'))->toBe([])
        ->and($outside->json())->toBe($nobody->json());
})->group('auth', 'tenant', 'sec');

it('keeps the search by national id inside the scope of employee.view as well', function () {
    $world = ScopeFixtures::world();
    [, $admin] = Employees::person(null, $world['tenant']);
    seedEmployee($admin, $world['tenant'], 'OUT', ['national_id' => '222222222', 'department_id' => $world['dept']['SUPPORT']]);
    [, $token] = Employees::person(['employee.view' => 'DEPARTMENT', 'employee.personal_data.view' => 'TENANT'], $world['tenant'], $world['emp']['E-sales1']);

    expect(Employees::call($token, $world['tenant'], 'GET', Employees::URI.'?filter[national_id]=222222222')->assertOk()->json('data'))->toBe([]);
})->group('auth', 'tenant', 'sec');

it('still finds an employee whose national id was indexed under the previous key version', function () {
    [$tenant, $token] = Employees::person();
    seedEmployee($token, $tenant, 'A-1', ['national_id' => '079201003456']);

    // The blind index key is replaced: version 2 writes from now on, version 1 stays so that what it wrote can be found.
    $first = config('security.blind_index.versions.1');
    config(['security.blind_index' => ['current' => 2, 'versions' => [1 => $first, 2 => base64_encode(str_pad('index-two', 32, '!'))]]]);
    app()->forgetInstance(BlindIndex::class);
    seedEmployee($token, $tenant, 'B-2', ['national_id' => '123456789']);

    expect(listedCodes($token, $tenant, 'filter[national_id]=079201003456'))->toBe(['A-1'])
        ->and(listedCodes($token, $tenant, 'filter[national_id]=123456789'))->toBe(['B-2'])
        ->and(Fx::db()->table('employees')->where('employee_code', 'B-2')->value('national_id_index'))->toStartWith('v2:')
        ->and(Fx::db()->table('employees')->where('employee_code', 'A-1')->value('national_id_index'))->toStartWith('v1:');
})->group('auth', 'tenant', 'sec');
