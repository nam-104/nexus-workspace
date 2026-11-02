<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Contracts\TenantResolver;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Pest\TestSuite;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\SchemaFixtures as Fx;
use Tests\TestCase;

// Task P1-05: the tenant kernel as a real HTTP request sees it (authenticated user, X-Tenant-ID or subdomain,
// membership, tenant context, row-level security), against the migrated schema and the application role.

const PING = '/api/v1/ping-tenant';

beforeEach(function () {
    config(['tenancy.base_domain' => 'example.test', 'logging.default' => 'null']);
    Log::forgetChannel();

    // Probe routes that use the tenant-bound model the way real endpoints will.
    Route::middleware(['api', 'auth', 'tenant', SubstituteBindings::class])->prefix('api/test')->group(function () {
        Route::get('departments/{department}', fn (Department $department) => ['data' => ['id' => $department->id]]);
        Route::post('departments', function (Request $request) {
            $department = Department::query()->create($request->all());

            return ['data' => ['id' => $department->id, 'tenant_id' => $department->tenant_id]];
        });
        Route::post('departments-then-fail', function (Request $request) {
            Department::query()->create($request->all());

            throw new RuntimeException('failure in the middle of the request');
        });
        Route::get('log', function () {
            Log::info('probe line');

            return ['data' => 'ok'];
        });
    });
});

function currentTest(): TestCase
{
    $test = TestSuite::getInstance()->test;

    if (! $test instanceof TestCase) {
        throw new LogicException('No Laravel test case is running.');
    }

    return $test;
}

/**
 * One JSON request. Headers and the signed-in user are set for this request only, so nothing from an earlier
 * request in the same test leaks into it.
 *
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function call(?User $user, string $method, string $uri, array $headers = [], array $body = []): TestResponse
{
    $test = currentTest();
    $test->flushHeaders();
    app('auth')->forgetGuards();
    // The authentication middleware makes its guard the default one, and in a test that outlives the request: start
    // every request from the configured default, as a new process would.
    app('auth')->shouldUse('web');

    if ($user !== null) {
        $test->actingAs($user);
    }

    return $test->withHeaders($headers)->json($method, $uri, $body);
}

/**
 * @return array<string, string>
 */
function tenantHeader(string $tenantId): array
{
    return ['X-Tenant-ID' => $tenantId];
}

function slugOf(string $tenantId): string
{
    return (string) Fx::db()->table('tenants')->where('id', $tenantId)->value('slug');
}

/** A user with a membership of the given status in the tenant. */
function memberOf(string $tenantId, string $status = 'ACTIVE', bool $deleted = false): User
{
    $userId = Fx::user();
    Fx::membership($tenantId, $userId, $status, null, $deleted);

    return User::query()->findOrFail($userId);
}

/** Tenant id the database session believes in right now (empty when none). */
function sessionTenant(): string
{
    $value = DB::selectOne("select coalesce(current_setting('app.current_tenant_id', true), '') as tenant")?->tenant;

    return is_string($value) ? $value : '';
}

it('answers with the tenant of an active member', function () {
    $tenant = Fx::tenant();

    call(memberOf($tenant), 'GET', PING, tenantHeader($tenant))
        ->assertOk()->assertExactJson(['data' => ['tenant_id' => $tenant]]);
})->group('tenant');

it('requires authentication before anything about the tenant', function () {
    $tenant = Fx::tenant();

    call(null, 'GET', PING, tenantHeader($tenant))->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    call(null, 'GET', PING)->assertUnauthorized();
})->group('tenant', 'sec');

it('rejects a malformed X-Tenant-ID with 400 without touching the database', function (string $header) {
    $user = memberOf(Fx::tenant());

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $response = call($user, 'GET', PING, tenantHeader($header));

    expect($queries)->toBe(0);
    $response->assertStatus(400)->assertJsonPath('error.code', 'tenant_not_identified');
})->with([
    'empty' => [''],
    'not a uuid' => ['acme'],
    'sql injection' => ["' OR '1'='1' --"],
    'stacked statement' => ["0198a1c2-0000-7000-8000-000000000001'; DROP TABLE tenants;--"],
    'uuid with a suffix' => ['0198a1c2-0000-7000-8000-000000000001-x'],
    'braces' => ['{0198a1c2-0000-7000-8000-000000000001}'],
])->group('tenant', 'sec');

it('does not fall back to the subdomain when the header is malformed', function () {
    $tenant = Fx::tenant();

    call(memberOf($tenant), 'GET', 'http://'.slugOf($tenant).'.example.test'.PING, tenantHeader('garbage'))
        ->assertStatus(400);
})->group('tenant', 'sec');

it('prefers the header over the subdomain', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    $userId = Fx::user();
    Fx::membership($a, $userId);
    Fx::membership($b, $userId);

    call(User::query()->findOrFail($userId), 'GET', 'http://'.slugOf($a).'.example.test'.PING, tenantHeader($b))
        ->assertOk()->assertJsonPath('data.tenant_id', $b);
})->group('tenant');

it('accepts an uppercase UUID header and resolves the same tenant', function () {
    $tenant = Fx::tenant();

    call(memberOf($tenant), 'GET', PING, tenantHeader(strtoupper($tenant)))
        ->assertOk()->assertJsonPath('data.tenant_id', $tenant);
})->group('tenant');

it('answers 400 for an unknown and for a suspended tenant, with the same body', function () {
    $user = memberOf(Fx::tenant());
    $suspended = Fx::tenant('SUSPENDED');
    Fx::membership($suspended, $user->id);

    $unknown = call($user, 'GET', PING, tenantHeader('0198a1c2-0000-7000-8000-0000000000ff'));
    $gone = call($user, 'GET', PING, tenantHeader($suspended));

    $unknown->assertStatus(400);
    $gone->assertStatus(400);
    expect($gone->json())->toBe($unknown->json());
})->group('tenant', 'sec');

it('answers 400 for a tenant that is pending or expired', function (string $status) {
    $tenant = Fx::tenant($status);

    call(memberOf($tenant), 'GET', PING, tenantHeader($tenant))->assertStatus(400);
})->with(['PENDING', 'EXPIRED'])->group('tenant');

it('answers 400 when the request names no tenant at all', function () {
    call(memberOf(Fx::tenant()), 'GET', PING)->assertStatus(400)->assertJsonPath('error.code', 'tenant_not_identified');
})->group('tenant');

it('answers 403 for a user who is not a member of the tenant', function () {
    $tenant = Fx::tenant();

    call(memberOf(Fx::tenant()), 'GET', PING, tenantHeader($tenant))
        ->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
})->group('tenant', 'sec');

it('answers 403 for a membership that is not ACTIVE or was deleted', function (string $status, bool $deleted) {
    $tenant = Fx::tenant();

    call(memberOf($tenant, $status, $deleted), 'GET', PING, tenantHeader($tenant))->assertForbidden();
})->with([
    'invited' => ['INVITED', false],
    'suspended' => ['SUSPENDED', false],
    'soft-deleted' => ['ACTIVE', true],
])->group('tenant', 'sec');

it('checks the membership again on every request', function () {
    $tenant = Fx::tenant();
    $userId = Fx::user();
    $membership = Fx::membership($tenant, $userId);
    $user = User::query()->findOrFail($userId);

    call($user, 'GET', PING, tenantHeader($tenant))->assertOk();

    Fx::db()->table('tenant_users')->where('id', $membership)->update(['status' => 'SUSPENDED']);

    call($user, 'GET', PING, tenantHeader($tenant))->assertForbidden();
})->group('tenant', 'sec');

// Subdomain strategy (BASE_DOMAIN).

it('resolves the tenant from the subdomain of the base domain', function (string $host) {
    $tenant = Fx::tenant();

    call(memberOf($tenant), 'GET', 'http://'.str_replace('{slug}', slugOf($tenant), $host).PING)
        ->assertOk()->assertJsonPath('data.tenant_id', $tenant);
})->with([
    'plain' => ['{slug}.example.test'],
    'uppercase host' => ['{slug}.EXAMPLE.test'],
])->group('tenant');

it('does not resolve a tenant from a host outside the base domain', function (string $host) {
    $tenant = Fx::tenant();

    call(memberOf($tenant), 'GET', 'http://'.str_replace('{slug}', slugOf($tenant), $host).PING)->assertStatus(400);
})->with([
    'base domain as a prefix of another host' => ['{slug}.example.test.evil.com'],
    'suffix without the dot' => ['{slug}example.test'],
    'nested labels' => ['x.{slug}.example.test'],
    'apex without subdomain' => ['example.test'],
    'unrelated host' => ['{slug}.other.test'],
    'invalid label' => ['-bad-.example.test'],
])->group('tenant', 'sec');

it('never asks the resolver about a host that is not a single label under the base domain', function () {
    /** @var ArrayObject<int, string> $asked */
    $asked = new ArrayObject;
    app()->instance(TenantResolver::class, new class($asked) implements TenantResolver
    {
        /** @param ArrayObject<int, string> $asked */
        public function __construct(private readonly ArrayObject $asked) {}

        public function activeIdById(string $id): ?string
        {
            $this->asked[] = $id;

            return null;
        }

        public function activeIdBySlug(string $slug): ?string
        {
            $this->asked[] = $slug;

            return null;
        }
    });
    $user = memberOf(Fx::tenant());

    foreach (['x.acme.example.test', '-bad-.example.test', 'example.test', 'acme.example.test.evil.com', 'acme.other.test'] as $host) {
        call($user, 'GET', 'http://'.$host.PING)->assertStatus(400);
    }
    expect($asked->getArrayCopy())->toBe([]);

    call($user, 'GET', 'http://acme.example.test'.PING)->assertStatus(400);
    expect($asked->getArrayCopy())->toBe(['acme']);
})->group('tenant', 'sec');

it('does not use the subdomain when no base domain is configured', function () {
    config(['tenancy.base_domain' => null]);
    $tenant = Fx::tenant();

    call(memberOf($tenant), 'GET', 'http://'.slugOf($tenant).'.example.test'.PING)->assertStatus(400);
})->group('tenant');

it('does not resolve a suspended tenant from its subdomain', function () {
    $tenant = Fx::tenant('SUSPENDED');

    call(memberOf($tenant), 'GET', 'http://'.slugOf($tenant).'.example.test'.PING)->assertStatus(400);
})->group('tenant');

// Nothing from the body or the query decides the tenant; other tenants' data stays out of reach.

it('ignores a tenant_id sent in the query string', function () {
    $mine = Fx::tenant();
    $other = Fx::tenant();

    call(memberOf($mine), 'GET', PING.'?tenant_id='.$other, tenantHeader($mine))
        ->assertOk()->assertJsonPath('data.tenant_id', $mine);
})->group('tenant', 'sec');

it('ignores a tenant_id sent in the body and creates the record in the verified tenant', function () {
    $mine = Fx::tenant();
    $other = Fx::tenant();

    $response = call(memberOf($mine), 'POST', '/api/test/departments', tenantHeader($mine), ['name' => 'Eng', 'code' => 'ENG', 'tenant_id' => $other]);

    $response->assertOk()->assertJsonPath('data.tenant_id', $mine);
    $stored = Fx::db()->table('departments')->where('id', $response->json('data.id'))->value('tenant_id');
    expect($stored)->toBe($mine)
        ->and(Fx::db()->table('departments')->where('tenant_id', $other)->count())->toBe(0);
})->group('tenant', 'sec');

it('answers 404 for a resource that belongs to another tenant', function () {
    $mine = Fx::tenant();
    $other = Fx::tenant();
    $user = memberOf($mine);
    $theirs = Fx::department($other);
    $ours = Fx::department($mine, 'OWN');

    call($user, 'GET', "/api/test/departments/{$theirs}", tenantHeader($mine))
        ->assertNotFound()->assertJsonPath('error.code', 'not_found');
    call($user, 'GET', "/api/test/departments/{$ours}", tenantHeader($mine))
        ->assertOk()->assertJsonPath('data.id', $ours);
})->group('tenant', 'sec');

it('does not let a member of two tenants read one tenant through the other', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    $userId = Fx::user();
    Fx::membership($a, $userId);
    Fx::membership($b, $userId);
    $user = User::query()->findOrFail($userId);
    $inB = Fx::department($b);

    call($user, 'GET', "/api/test/departments/{$inB}", tenantHeader($a))->assertNotFound();
    call($user, 'GET', "/api/test/departments/{$inB}", tenantHeader($b))->assertOk();
})->group('tenant', 'sec');

// The context belongs to one request only.

it('leaves no tenant behind after a request, in the container or in the database session', function () {
    $tenant = Fx::tenant();

    call(memberOf($tenant), 'GET', PING, tenantHeader($tenant))->assertOk();

    expect(app(TenantContext::class)->current())->toBeNull()
        ->and(app()->bound('current_tenant_id'))->toBeFalse()
        ->and(sessionTenant())->toBe('')
        ->and(DB::transactionLevel())->toBe(0);
})->group('tenant', 'sec');

it('does not carry the tenant of one request into the next', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    $userA = memberOf($a);
    $userB = memberOf($b);
    $inA = Fx::department($a);

    call($userA, 'GET', PING, tenantHeader($a))->assertJsonPath('data.tenant_id', $a);
    call($userB, 'GET', PING, tenantHeader($b))->assertJsonPath('data.tenant_id', $b);
    call($userB, 'GET', "/api/test/departments/{$inA}", tenantHeader($b))->assertNotFound();
    call($userB, 'GET', PING)->assertStatus(400);
})->group('tenant', 'sec');

it('keeps tenants apart over many alternating requests through PgBouncer', function () {
    config(['database.connections.pooled_app' => config('database.connections.pgsql_pooled'), 'database.default' => 'pooled_app']);
    DB::purge('pooled_app');

    try {
        DB::connection('pooled_app')->selectOne('select 1');
    } catch (QueryException $e) {
        if (getenv('NEXUS_REQUIRE_POOL')) {
            throw $e;
        }

        Assert::markTestSkipped('PgBouncer is not reachable: '.$e->getMessage());
    }

    $a = Fx::tenant();
    $b = Fx::tenant();
    $userA = memberOf($a);
    $userB = memberOf($b);
    $deptA = Fx::department($a);
    $deptB = Fx::department($b);

    foreach (range(1, 15) as $round) {
        call($userA, 'GET', "/api/test/departments/{$deptA}", tenantHeader($a))->assertOk();
        call($userB, 'GET', "/api/test/departments/{$deptA}", tenantHeader($b))->assertNotFound();
        call($userB, 'GET', "/api/test/departments/{$deptB}", tenantHeader($b))->assertOk();
        call($userA, 'GET', "/api/test/departments/{$deptB}", tenantHeader($a))->assertNotFound();
        expect(sessionTenant())->toBe('');
    }
})->group('tenant', 'sec');

it('rolls the request back and cleans the context when the request fails', function () {
    $tenant = Fx::tenant();

    call(memberOf($tenant), 'POST', '/api/test/departments-then-fail', tenantHeader($tenant), ['name' => 'Ghost', 'code' => 'GHOST'])
        ->assertStatus(500)->assertJsonPath('error.code', 'server_error');

    expect(Fx::db()->table('departments')->where('tenant_id', $tenant)->count())->toBe(0)
        ->and(app(TenantContext::class)->current())->toBeNull()
        ->and(sessionTenant())->toBe('')
        ->and(DB::transactionLevel())->toBe(0);
})->group('tenant');

it('commits the request when it succeeds', function () {
    $tenant = Fx::tenant();

    call(memberOf($tenant), 'POST', '/api/test/departments', tenantHeader($tenant), ['name' => 'Kept', 'code' => 'KEPT'])->assertOk();

    expect(Fx::db()->table('departments')->where('tenant_id', $tenant)->count())->toBe(1);
})->group('tenant');

it('does not run the route for a non-member', function () {
    $tenant = Fx::tenant();

    call(memberOf(Fx::tenant()), 'POST', '/api/test/departments', tenantHeader($tenant), ['name' => 'No', 'code' => 'NO'])
        ->assertForbidden();

    expect(Fx::db()->table('departments')->count())->toBe(0);
})->group('tenant', 'sec');

// Logging.

it('puts tenant_id and request_id in every log line of the request, and nothing after it', function () {
    $tenant = Fx::tenant();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = ['message' => $event->message, 'context' => $event->context];
    });

    $response = call(memberOf($tenant), 'GET', '/api/test/log', [
        ...tenantHeader($tenant),
        'Authorization' => 'Bearer secret-token-value',
        'X-Request-ID' => 'client-request-0001',
    ]);

    $response->assertOk()->assertHeader('X-Request-ID', 'client-request-0001');
    $line = collect($logged)->firstWhere('message', 'probe line');
    expect($line['context'] ?? null)->toMatchArray(['tenant_id' => $tenant, 'request_id' => 'client-request-0001'])
        ->and(json_encode($logged))->not->toContain('secret-token-value');

    $seen = count($logged);
    Log::info('after the request');
    expect(array_slice($logged, $seen)[0]['context'] ?? null)->toBe([]);
})->group('tenant', 'sec');

it('replaces a request id that is unsafe to log and generates one when none is sent', function (?string $sent) {
    $tenant = Fx::tenant();

    $response = call(memberOf($tenant), 'GET', PING, [...tenantHeader($tenant), ...($sent === null ? [] : ['X-Request-ID' => $sent])]);

    $id = $response->headers->get('X-Request-ID');
    expect($id === $sent)->toBeFalse()
        ->and(Str::isUuid((string) $id))->toBeTrue();
})->with([
    'none' => [null],
    'too short' => ['abc'],
    'newline injection' => ["abc123456\nforged=1"],
    'too long' => [str_repeat('a', 65)],
    'spaces' => ['has space in id'],
])->group('tenant', 'sec');

it('adds the request id to errors that stop before the tenant is known', function () {
    call(null, 'GET', PING)->assertUnauthorized()->assertHeader('X-Request-ID');
})->group('tenant');
