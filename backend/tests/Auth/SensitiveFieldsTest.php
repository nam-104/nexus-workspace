<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Infrastructure\Persistence\Models\UserRole;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Database\Query\ListResponse;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\Resources\MisdeclaredResource;
use Tests\Support\Resources\SampleEmployeeResource;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-10 (step 10.6): sensitive fields (salary, contract, personal data) leave the response when the caller may
// not see them, shown with a stand-in resource because the employee module comes in Phase 2.

const SENSITIVE = ['salary', 'contract_number', 'national_id'];

/** Someone who may see all three groups, in a role of the workspace's own: no built-in role but Owner has them (P2-03). */
const SENSITIVE_GRANTS = ['employee.salary.view' => 'TENANT', 'employee.contract.view' => 'TENANT', 'employee.personal_data.view' => 'TENANT'];

/**
 * @return array<string, mixed>
 */
function sampleEmployee(int $i, ?int $salary = 25_000_000): array
{
    return ['id' => "e-{$i}", 'full_name' => "Employee {$i}", 'salary' => $salary, 'contract_number' => "HD-{$i}", 'national_id' => "0790{$i}"];
}

beforeEach(function () {
    $rows = fn (Request $request) => array_map(fn (int $i) => sampleEmployee($i), range(1, max(1, (int) $request->query('rows', '1'))));

    Route::middleware(['api', 'auth:sanctum', 'tenant'])->group(function () use ($rows) {
        Route::get('/api/test/sensitive/one', fn () => new SampleEmployeeResource(sampleEmployee(1)));
        Route::get('/api/test/sensitive/no-salary', fn () => new SampleEmployeeResource(sampleEmployee(1, salary: null)));
        Route::get('/api/test/sensitive/list', fn (Request $request) => SampleEmployeeResource::collection($rows($request)));
        Route::get('/api/test/sensitive/page', function (Request $request) use ($rows) {
            $items = $rows($request);

            return ListResponse::of(new LengthAwarePaginator($items, count($items), 100), SampleEmployeeResource::class);
        });
    });
    Route::middleware(['api', 'auth:sanctum'])->get('/api/test/sensitive/no-tenant', fn () => new SampleEmployeeResource(sampleEmployee(1)));
    Route::middleware(['api'])->get('/api/test/sensitive/anonymous', fn () => new SampleEmployeeResource(sampleEmployee(1)));
});

function sensitiveWorkspace(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());

    return $tenant;
}

/**
 * A member holding the built-in roles named, plus a role of their own with the given grants (permission => scope).
 *
 * @param  list<string>  $roles
 * @param  array<string, string>  $grants
 * @return array{0: User, 1: string}
 */
function sensitiveViewer(string $tenant, array $roles = [], array $grants = [], bool $owner = false): array
{
    $user = User::factory()->state(['password_hash' => 'password'])->create();
    $membership = Fx::membership($tenant, $user->id);
    Fx::db()->table('tenant_users')->where('id', $membership)->update(['is_owner' => $owner]);
    $roleIds = array_map(fn (string $code) => (string) Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', $code)->value('id'), $roles);
    if ($grants !== []) {
        $roleIds[] = $own = Fx::role($tenant, 'own_'.substr(md5((string) $user->id), 0, 8));
        foreach ($grants as $permission => $scope) {
            Fx::db()->table('role_permissions')->insert([
                'tenant_id' => $tenant, 'role_id' => $own, 'data_scope' => $scope,
                'permission_id' => Fx::db()->table('permissions')->where('action', $permission)->value('id'),
            ]);
        }
    }
    foreach ($roleIds as $roleId) {
        Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role_id' => $roleId]);
    }
    $token = (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');

    return [$user, $token];
}

/**
 * @return TestResponse<Response>
 */
function sensitiveGet(string $token, string $tenant, string $uri): TestResponse
{
    return Http::send('GET', $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant]);
}

/**
 * The sensitive fields a response shows at the given path.
 *
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function sensitiveShown(TestResponse $response, string $path = 'data'): array
{
    return array_values(array_intersect(SENSITIVE, array_keys((array) $response->json($path))));
}

it('shows each sensitive field only to whoever holds its permission for the whole workspace', function (string $role, array $grants, bool $owner, array $shown) {
    $tenant = sensitiveWorkspace();
    [, $token] = sensitiveViewer($tenant, $role === '' ? [] : [$role], $grants, $owner);

    $response = sensitiveGet($token, $tenant, '/api/test/sensitive/one')->assertOk()
        ->assertJsonPath('data.id', 'e-1')
        ->assertJsonPath('data.full_name', 'Employee 1');

    expect(sensitiveShown($response))->toBe($shown);
})->with([
    'owner' => ['', [], true, SENSITIVE],
    // Admin holds no confidential permission by default since P2-03; with a role that grants them it sees all three.
    'admin' => ['admin', [], false, []],
    'admin, plus a role that grants all three groups' => ['admin', SENSITIVE_GRANTS, false, SENSITIVE],
    // The built-in Member role sees its own salary only (OWN). These records are arrays that cannot say whose they are,
    // so a narrow scope hides the field; real employee rows are in ScopedSensitiveFieldsTest (P1-11).
    'member' => ['member', [], false, []],
    'no role' => ['', [], false, []],
    'salary for the workspace' => ['', ['employee.salary.view' => 'TENANT'], false, ['salary']],
    'contract for the workspace' => ['', ['employee.contract.view' => 'TENANT'], false, ['contract_number']],
    'personal data for the workspace' => ['', ['employee.personal_data.view' => 'TENANT'], false, ['national_id']],
    'salary for a department, on a record that cannot say whose it is' => ['', ['employee.salary.view' => 'DEPARTMENT'], false, []],
    'salary of their own, on a record that cannot say whose it is' => ['', ['employee.salary.view' => 'OWN'], false, []],
    'member, plus salary for the workspace' => ['member', ['employee.salary.view' => 'TENANT'], false, ['salary']],
    'update without view' => ['', ['employee.salary.update' => 'TENANT', 'employee.view' => 'TENANT'], false, []],
])->group('auth', 'rbac', 'sec');

it('leaves the field out, not null, and keeps a null the caller may see', function () {
    $tenant = sensitiveWorkspace();
    [, $member] = sensitiveViewer($tenant, ['member']);
    [, $admin] = sensitiveViewer($tenant, ['admin'], SENSITIVE_GRANTS);

    sensitiveGet($member, $tenant, '/api/test/sensitive/one')->assertOk()->assertJsonMissingPath('data.salary');
    sensitiveGet($admin, $tenant, '/api/test/sensitive/no-salary')->assertOk()->assertJsonPath('data.salary', null);
    $body = (string) sensitiveGet($member, $tenant, '/api/test/sensitive/one')->getContent();
    expect($body)->not->toContain('25000000')
        ->and($body)->not->toContain('HD-1');
})->group('auth', 'rbac', 'sec');

it('drops the fields from every row of a collection and of a paged list', function (string $uri) {
    $tenant = sensitiveWorkspace();
    [, $member] = sensitiveViewer($tenant, ['member']);
    [, $admin] = sensitiveViewer($tenant, ['admin'], SENSITIVE_GRANTS);

    $hidden = sensitiveGet($member, $tenant, "{$uri}?rows=3")->assertOk()->assertJsonCount(3, 'data');
    $shown = sensitiveGet($admin, $tenant, "{$uri}?rows=3")->assertOk()->assertJsonCount(3, 'data');
    foreach (range(0, 2) as $row) {
        expect(sensitiveShown($hidden, "data.{$row}"))->toBe([])
            ->and(sensitiveShown($shown, "data.{$row}"))->toBe(SENSITIVE);
    }
})->with(['collection' => '/api/test/sensitive/list', 'paged list' => '/api/test/sensitive/page'])->group('auth', 'rbac', 'sec');

it('reads the permissions once per request, however many rows there are', function (string $role) {
    // Sanctum writes the token's last use when the second has changed since the last write: with a moving clock a
    // request that crosses a second boundary has one statement more than the one before it. The clock stands still here.
    Carbon::setTestNow(Carbon::now());
    $tenant = sensitiveWorkspace();
    [, $token] = sensitiveViewer($tenant, [$role]);
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $queries = function (int $rows) use ($token, $tenant, &$log): array {
        $before = count($log);
        sensitiveGet($token, $tenant, "/api/test/sensitive/list?rows={$rows}")->assertOk();

        return array_slice($log, $before);
    };

    $queries(1); // warms the token's last use and the permission cache
    $many = $queries(30);
    $one = $queries(1);

    // The statements are in the message so that a run that counts differently (the mutation job did, now and then)
    // shows which one is extra.
    expect(count($many))->toBe(count($one), '30 rows:
'.implode('
', $many).'
1 row:
'.implode('
', $one));
})->with(['admin' => 'admin', 'member' => 'member'])->group('auth', 'rbac');

it('never shows sensitive fields to an integration token, even with every ability', function () {
    $tenant = sensitiveWorkspace();
    [, $owner] = sensitiveViewer($tenant, owner: true);
    $secret = (string) Http::send('POST', '/api/v1/integration-tokens', ['Authorization' => 'Bearer '.$owner, 'X-Tenant-ID' => $tenant], ['name' => 'ERP', 'abilities' => ['*']])
        ->assertCreated()->json('data.token');

    $response = Http::send('GET', '/api/test/sensitive/one', ['Authorization' => 'Bearer '.$secret])->assertOk()->assertJsonPath('data.id', 'e-1');
    expect(sensitiveShown($response))->toBe([])
        ->and(sensitiveShown(sensitiveGet($owner, $tenant, '/api/test/sensitive/one')))->toBe(SENSITIVE);
})->group('auth', 'rbac', 'sec');

it('shows nothing sensitive without a workspace or a signed-in person', function () {
    $tenant = sensitiveWorkspace();
    [, $owner] = sensitiveViewer($tenant, owner: true);

    $noTenant = Http::send('GET', '/api/test/sensitive/no-tenant', ['Authorization' => 'Bearer '.$owner])->assertOk();
    $anonymous = Http::send('GET', '/api/test/sensitive/anonymous', ['X-Tenant-ID' => $tenant])->assertOk();

    expect(sensitiveShown($noTenant))->toBe([])->and(sensitiveShown($anonymous))->toBe([]);
})->group('auth', 'rbac', 'sec');

it('checks the cookie session of the web app the same way', function () {
    $tenant = sensitiveWorkspace();
    [$admin] = sensitiveViewer($tenant, ['admin'], SENSITIVE_GRANTS);
    [$member] = sensitiveViewer($tenant, ['member']);

    AuthFlow::reset();
    AuthFlow::login($admin)->assertOk();
    expect(sensitiveShown(AuthFlow::send('GET', '/api/test/sensitive/one', headers: ['X-Tenant-ID' => $tenant])->assertOk()))->toBe(SENSITIVE);

    AuthFlow::reset();
    AuthFlow::login($member)->assertOk();
    expect(sensitiveShown(AuthFlow::send('GET', '/api/test/sensitive/one', headers: ['X-Tenant-ID' => $tenant])->assertOk()))->toBe([]);
})->group('auth', 'rbac', 'sec');

it('follows a change of roles on the very next request', function () {
    $tenant = sensitiveWorkspace();
    [$user, $token] = sensitiveViewer($tenant, ['member']);
    expect(sensitiveShown(sensitiveGet($token, $tenant, '/api/test/sensitive/one')))->toBe([]);

    // A role of the workspace's own that grants the three groups: no built-in role but Owner does since P2-03.
    $granting = Fx::role($tenant, 'granting');
    foreach (SENSITIVE_GRANTS as $permission => $scope) {
        Fx::db()->table('role_permissions')->insert(['tenant_id' => $tenant, 'role_id' => $granting, 'data_scope' => $scope, 'permission_id' => Fx::db()->table('permissions')->where('action', $permission)->value('id')]);
    }
    TenantRun::as($tenant, fn () => UserRole::query()->create(['user_id' => $user->id, 'role_id' => $granting]));
    expect(sensitiveShown(sensitiveGet($token, $tenant, '/api/test/sensitive/one')))->toBe(SENSITIVE);

    TenantRun::as($tenant, fn () => UserRole::query()->where('user_id', $user->id)->where('role_id', $granting)->get()->each->delete());
    expect(sensitiveShown(sensitiveGet($token, $tenant, '/api/test/sensitive/one')))->toBe([]);
})->group('auth', 'rbac', 'sec');

it('uses the permissions of the workspace named by the request', function () {
    $tenant = sensitiveWorkspace();
    $other = sensitiveWorkspace();
    [$user, $token] = sensitiveViewer($tenant, ['admin'], SENSITIVE_GRANTS);
    Fx::membership($other, $user->id);
    Fx::db()->table('user_roles')->insert(['tenant_id' => $other, 'user_id' => $user->id, 'role_id' => Fx::db()->table('roles')->where('tenant_id', $other)->where('code', 'member')->value('id')]);

    expect(sensitiveShown(sensitiveGet($token, $tenant, '/api/test/sensitive/one')))->toBe(SENSITIVE)
        ->and(sensitiveShown(sensitiveGet($token, $other, '/api/test/sensitive/one')))->toBe([]);
})->group('auth', 'rbac', 'tenant', 'sec');

it('refuses a resource that guards a field it does not have, or with a permission not in the catalog', function (array $guards, string $error) {
    $resource = new MisdeclaredResource(['guards' => $guards, 'fields' => ['id' => 'e-1', 'salary' => 1]]);

    expect(fn () => $resource->toArray(request()))->toThrow($error);
})->with([
    'missing field' => [['salery' => 'employee.salary.view'], 'guards [salery]'],
    'unknown permission' => [['salary' => 'employee.salery.view'], 'Unknown permission [employee.salery.view]'],
])->group('rbac');

it('does not carry one workspace or person over to another within the same request', function () {
    $tenant = sensitiveWorkspace();
    $other = sensitiveWorkspace();
    [$admin, $token] = sensitiveViewer($tenant, ['admin'], SENSITIVE_GRANTS);
    Fx::membership($other, $admin->id);
    [$member] = sensitiveViewer($tenant, ['member']);
    // No tenant middleware: a route about several workspaces runs in each of them in turn.
    Route::middleware(['api', 'auth:sanctum'])->get('/api/test/sensitive/switch', function (Request $request) use ($tenant, $other, $member) {
        $render = fn (string $workspace) => app(TenantContext::class)->run($workspace, fn () => (new SampleEmployeeResource(sampleEmployee(1)))->resolve($request));
        $here = $render($tenant);
        $elsewhere = $render($other);
        $back = $render($tenant);
        $request->setUserResolver(fn () => $member);
        $asMember = $render($tenant);

        return ['data' => compact('here', 'elsewhere', 'back', 'asMember')];
    });

    $response = Http::send('GET', '/api/test/sensitive/switch', ['Authorization' => 'Bearer '.$token])->assertOk();

    expect(sensitiveShown($response, 'data.here'))->toBe(SENSITIVE)
        ->and(sensitiveShown($response, 'data.elsewhere'))->toBe([])
        ->and(sensitiveShown($response, 'data.back'))->toBe(SENSITIVE)
        ->and(sensitiveShown($response, 'data.asMember'))->toBe([]);
})->group('auth', 'rbac', 'tenant', 'sec');
