<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\Resources\ScopedEmployeeResource;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P1-11, step 11.4: a sensitive field given at a narrow scope (OWN, DEPARTMENT) shows on the records that scope
// reaches, and only there. Records are real employee rows of ScopeFixtures::world().

beforeEach(function () {
    Route::middleware(['api', 'auth:sanctum', 'tenant'])->get('/api/test/scoped-sensitive', fn () => ScopedEmployeeResource::collection(Employee::query()->orderBy('employee_code')->get()));
});

/**
 * @param  array{tenant: string, dept: array<string, string>, emp: array<string, string>}  $world
 * @param  array<string, string>  $grants
 * @return TestResponse<Response>
 */
function scopedSensitiveList(array $world, ?string $own, array $grants): TestResponse
{
    $person = ScopeFixtures::person($world['tenant'], $own === null ? null : $world['emp'][$own], $grants);

    return Http::send('GET', '/api/test/scoped-sensitive', ['Authorization' => 'Bearer '.ScopeFixtures::token($person), 'X-Tenant-ID' => $world['tenant']]);
}

/**
 * The rows that show a field, by employee code.
 *
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function scopedRowsShowing(TestResponse $response, string $field): array
{
    $codes = [];
    foreach ((array) $response->json('data') as $row) {
        if (is_array($row) && array_key_exists($field, $row)) {
            $codes[] = (string) $row['employee_code'];
        }
    }

    return $codes;
}

it('shows a sensitive field on the rows its scope reaches, and nowhere else', function (?string $own, string $scope, array $rows) {
    $world = ScopeFixtures::world();

    $response = scopedSensitiveList($world, $own, ['employee.salary.view' => $scope])->assertOk();

    expect($response->json('data'))->toHaveCount(7)
        ->and(scopedRowsShowing($response, 'salary'))->toBe($rows)
        ->and(scopedRowsShowing($response, 'contract_number'))->toBe([])
        ->and(scopedRowsShowing($response, 'national_id'))->toBe([]);
})->with([
    'OWN: the row of the person' => ['E-north', 'OWN', ['E-north']],
    'DEPARTMENT in a middle level' => ['E-north', 'DEPARTMENT', ['E-field', 'E-north']],
    'DEPARTMENT in a branch' => ['E-sales1', 'DEPARTMENT', ['E-field', 'E-north', 'E-sales1', 'E-sales2']],
    'TENANT: every row' => ['E-north', 'TENANT', ['E-field', 'E-hq', 'E-loose', 'E-north', 'E-sales1', 'E-sales2', 'E-support']],
    'OWN without an employee' => [null, 'OWN', []],
    'DEPARTMENT without a department' => ['E-loose', 'DEPARTMENT', []],
    'OWN without a department: still the own row' => ['E-loose', 'OWN', ['E-loose']],
])->group('auth', 'scope', 'rbac', 'sec');

it('decides each field by its own permission and scope', function () {
    $world = ScopeFixtures::world();

    $response = scopedSensitiveList($world, 'E-north', [
        'employee.salary.view' => 'DEPARTMENT',
        'employee.contract.view' => 'OWN',
        'employee.personal_data.view' => 'TENANT',
    ])->assertOk();

    expect(scopedRowsShowing($response, 'salary'))->toBe(['E-field', 'E-north'])
        ->and(scopedRowsShowing($response, 'contract_number'))->toBe(['E-north'])
        ->and(scopedRowsShowing($response, 'national_id'))->toHaveCount(7);
})->group('auth', 'scope', 'rbac', 'sec');

it('gives the built-in Member role no salary, contract or personal data at all (P2-03)', function () {
    $world = ScopeFixtures::world();
    $person = ScopeFixtures::person($world['tenant'], $world['emp']['E-north'], []);
    TenantRun::as($world['tenant'], fn () => app(ProvisionSystemRoles::class)());
    $member = Fx::db()->table('roles')->where('tenant_id', $world['tenant'])->where('code', 'member')->value('id');
    Fx::db()->table('user_roles')->insert(['tenant_id' => $world['tenant'], 'user_id' => $person->id, 'role_id' => $member]);

    $response = Http::send('GET', '/api/test/scoped-sensitive', ['Authorization' => 'Bearer '.ScopeFixtures::token($person), 'X-Tenant-ID' => $world['tenant']])->assertOk();

    foreach (['salary', 'contract_number', 'national_id'] as $field) {
        expect(scopedRowsShowing($response, $field))->toBe([], $field);
    }
})->group('auth', 'scope', 'rbac', 'sec');

it('shows no sensitive field for PARTICIPANT, which reaches no employee row', function () {
    $world = ScopeFixtures::world();

    $response = scopedSensitiveList($world, 'E-north', ['employee.salary.view' => 'PARTICIPANT'])->assertOk();

    expect(scopedRowsShowing($response, 'salary'))->toBe([]);
})->group('auth', 'scope', 'rbac');

it('works out the scope once per request, however many rows the list has', function () {
    Carbon::setTestNow(Carbon::now());
    $world = ScopeFixtures::world();
    $person = ScopeFixtures::person($world['tenant'], $world['emp']['E-north'], ['employee.salary.view' => 'DEPARTMENT', 'employee.contract.view' => 'OWN']);
    $headers = ['Authorization' => 'Bearer '.ScopeFixtures::token($person), 'X-Tenant-ID' => $world['tenant']];

    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $queries = function () use ($headers, &$log): int {
        $before = count($log);
        Http::send('GET', '/api/test/scoped-sensitive', $headers)->assertOk();

        return count($log) - $before;
    };

    $queries(); // warms the token's last use and the permission cache
    $few = $queries();
    foreach (range(1, 40) as $i) {
        Fx::employee($world['tenant'], "X{$i}", $world['dept']['FIELD']);
    }
    $many = $queries();

    expect($many)->toBe($few);
})->group('auth', 'scope');
