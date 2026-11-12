<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P1-12, step 12.4a: platform administrators are made by artisan only, /admin/* answers 404 to everyone else, and
// GET /admin/tenants lists every tenant with the super-admin role.

const ADMIN_TENANTS_URI = '/api/v1/admin/tenants';

/**
 * A signed-in person (phone token), a platform administrator or not.
 *
 * @return array{id: string, email: string, headers: array<string, string>}
 */
function platformPerson(bool $admin): array
{
    $user = ScopeFixtures::person(Fx::tenant(), null, []);
    if ($admin) {
        Fx::db()->table('platform_admins')->insert(['user_id' => $user->id]);
    }

    return ['id' => (string) $user->id, 'email' => $user->email, 'headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($user)]];
}

/**
 * Entries of one action, oldest first, with their values decoded.
 *
 * @return list<array{tenant_id: string|null, resource_type: string|null, resource_id: string|null, old_values: mixed, new_values: mixed}>
 */
function platformAuditEntries(string $action): array
{
    $entries = [];
    foreach (Fx::db()->table('audit_logs')->where('action', $action)->orderBy('id')->get() as $row) {
        $entries[] = [
            'tenant_id' => $row->tenant_id,
            'resource_type' => $row->resource_type,
            'resource_id' => $row->resource_id,
            'old_values' => $row->old_values === null ? null : json_decode((string) $row->old_values, true),
            'new_values' => $row->new_values === null ? null : json_decode((string) $row->new_values, true),
        ];
    }

    return $entries;
}

/**
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function readTenants(array $headers, string $query = ''): TestResponse
{
    return Http::send('GET', ADMIN_TENANTS_URI.$query, $headers);
}

/**
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function tenantSlugs(TestResponse $response): array
{
    return array_values(array_map(strval(...), (array) $response->json('data.*.slug')));
}

it('lets a platform administrator in and sends everyone else away with 404', function () {
    $admin = platformPerson(true);
    $person = platformPerson(false);
    $owner = ScopeFixtures::person(Fx::tenant(), null, []);
    Fx::db()->table('tenant_users')->where('user_id', $owner->id)->update(['is_owner' => true]);
    $workspace = (string) Fx::db()->table('tenant_users')->where('user_id', $owner->id)->value('tenant_id');
    $integration = (string) Http::send('POST', '/api/v1/integration-tokens', ['Authorization' => 'Bearer '.ScopeFixtures::token($owner), 'X-Tenant-ID' => $workspace], ['name' => 'ERP', 'abilities' => ['*']])->assertCreated()->json('data.token');

    readTenants($admin['headers'])->assertOk();
    readTenants($person['headers'])->assertNotFound()->assertJsonPath('error.code', 'not_found');
    // Even the owner of a workspace, and even a workspace token with every ability, learn nothing of /admin.
    readTenants(['Authorization' => 'Bearer '.ScopeFixtures::token($owner)])->assertNotFound();
    readTenants(['Authorization' => 'Bearer '.$integration])->assertNotFound();
    readTenants([])->assertUnauthorized();
})->group('auth', 'admin', 'rbac');

it('lists every tenant with its state, plan and number of members', function () {
    $admin = platformPerson(true);
    $big = Fx::tenant();
    $empty = Fx::tenant('SUSPENDED');
    Fx::db()->table('tenants')->where('id', $big)->update(['slug' => 'big', 'name' => 'Big', 'plan_code' => 'BUSINESS']);
    Fx::db()->table('tenants')->where('id', $empty)->update(['slug' => 'empty', 'name' => 'Empty']);
    Fx::membership($big, Fx::user());
    Fx::membership($big, Fx::user());
    Fx::membership($big, Fx::user(), deleted: true);

    $rows = [];
    foreach ((array) readTenants($admin['headers'], '?per_page=100')->assertOk()->json('data') as $row) {
        $rows[$row['slug']] = $row;
    }

    expect($rows['big'])->toBe([
        'id' => $big,
        'name' => 'Big',
        'slug' => 'big',
        'status' => 'ACTIVE',
        'plan_code' => 'BUSINESS',
        'member_count' => 2,
        'created_at' => $rows['big']['created_at'],
    ])->and($rows['empty']['member_count'])->toBe(0)
        ->and($rows['empty']['status'])->toBe('SUSPENDED');
})->group('auth', 'admin', 'tenant');

it('filters, sorts and pages the tenants', function () {
    $admin = platformPerson(true);
    // Created in the future, so they are the newest of the platform: bravo, then alpha, then charlie.
    foreach (['bravo' => ['ACTIVE', '2031-01-03'], 'alpha' => ['SUSPENDED', '2031-01-02'], 'charlie' => ['ACTIVE', '2031-01-01']] as $slug => [$status, $created]) {
        Fx::db()->table('tenants')->where('id', Fx::tenant($status))->update(['slug' => $slug, 'name' => ucfirst($slug), 'created_at' => $created, 'plan_code' => $slug === 'charlie' ? 'BUSINESS' : 'STARTER']);
    }
    $mine = fn (string $query) => array_values(array_filter(tenantSlugs(readTenants($admin['headers'], $query)->assertOk()), fn (string $slug) => in_array($slug, ['alpha', 'bravo', 'charlie'], true)));

    expect($mine('?per_page=100'))->toBe(['bravo', 'alpha', 'charlie'])
        ->and($mine('?per_page=100&sort=created_at'))->toBe(['charlie', 'alpha', 'bravo'])
        ->and($mine('?per_page=100&filter[plan_code]=BUSINESS'))->toBe(['charlie'])
        ->and($mine('?per_page=100&sort=slug'))->toBe(['alpha', 'bravo', 'charlie'])
        ->and($mine('?per_page=100&sort=-name'))->toBe(['charlie', 'bravo', 'alpha'])
        ->and($mine('?per_page=100&filter[status]=SUSPENDED&sort=slug'))->toBe(['alpha'])
        ->and(readTenants($admin['headers'], '?per_page=2&page=2&sort=slug')->assertOk()->json('meta.per_page'))->toBe(2);

    readTenants($admin['headers'], '?sort=plan_code')->assertUnprocessable();
    readTenants($admin['headers'], '?filter[slug]=alpha')->assertUnprocessable();
})->group('auth', 'admin');

it('asks the database the same number of questions however many tenants there are', function () {
    $admin = platformPerson(true);
    Carbon\Carbon::setTestNow(Carbon\Carbon::now());
    $count = function () use ($admin): int {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        readTenants($admin['headers'], '?per_page=100')->assertOk();

        return $queries;
    };

    $count(); // the first call fills the caches
    $few = $count();
    foreach (range(1, 15) as $i) {
        Fx::membership(Fx::tenant(), Fx::user());
    }

    expect($count())->toBe($few);
})->group('auth', 'admin');

it('makes an account an administrator with the command, once, and leaves an audit entry', function () {
    $user = ScopeFixtures::person(Fx::tenant(), null, []);
    $email = strtoupper($user->email);

    expect(Artisan::call('platform-admin:grant', ['email' => $email]))->toBe(0);
    expect(Artisan::call('platform-admin:grant', ['email' => $user->email]))->toBe(0);

    $entries = platformAuditEntries('platform_admin.granted');
    expect(Fx::db()->table('platform_admins')->where('user_id', $user->id)->count())->toBe(1)
        ->and($entries)->toHaveCount(1)
        ->and([$entries[0]['tenant_id'], $entries[0]['resource_type'], $entries[0]['resource_id']])->toBe([null, 'user', (string) $user->id])
        ->and($entries[0]['new_values'])->toBe(['email' => $user->email]);

    readTenants(['Authorization' => 'Bearer '.ScopeFixtures::token($user)])->assertOk();
})->group('auth', 'admin', 'audit');

it('refuses to make an administrator of an unknown or inactive account', function () {
    $inactive = Fx::user('INACTIVE');
    $email = (string) Fx::db()->table('users')->where('id', $inactive)->value('email');

    expect(Artisan::call('platform-admin:grant', ['email' => 'nobody@example.test']))->toBe(1)
        ->and(Artisan::call('platform-admin:grant', ['email' => $email]))->toBe(1)
        ->and(Fx::db()->table('platform_admins')->count())->toBe(0)
        ->and(Fx::db()->table('audit_logs')->where('action', 'platform_admin.granted')->count())->toBe(0);
})->group('auth', 'admin');

it('takes administration away with the command, at once, and leaves an audit entry', function () {
    $admin = platformPerson(true);
    readTenants($admin['headers'])->assertOk();

    expect(Artisan::call('platform-admin:revoke', ['email' => $admin['email']]))->toBe(0)
        ->and(Artisan::call('platform-admin:revoke', ['email' => $admin['email']]))->toBe(1)
        ->and(Artisan::call('platform-admin:revoke', ['email' => 'nobody@example.test']))->toBe(1);

    readTenants($admin['headers'])->assertNotFound();
    $entries = platformAuditEntries('platform_admin.revoked');
    expect($entries)->toHaveCount(1)
        ->and($entries[0]['old_values'])->toBe(['email' => $admin['email']])
        ->and(Fx::db()->table('users')->where('id', $admin['id'])->count())->toBe(1);
})->group('auth', 'admin', 'audit');

it('lets the application role read platform_admins but not change it', function () {
    $user = Fx::user();
    $write = fn (Closure $statement) => Fx::sqlState($statement);

    Fx::db()->table('platform_admins')->insert(['user_id' => $user]);

    expect($write(fn () => DB::table('platform_admins')->insert(['user_id' => Fx::user()])))->toBe('42501')
        ->and($write(fn () => DB::table('platform_admins')->where('user_id', $user)->delete()))->toBe('42501')
        ->and($write(fn () => DB::table('platform_admins')->update(['created_at' => now()])))->toBe('42501')
        ->and($write(fn () => DB::statement('truncate platform_admins')))->toBe('42501')
        ->and(DB::table('platform_admins')->where('user_id', $user)->exists())->toBeTrue();
})->group('auth', 'admin', 'db');

it('forgets the administrator when the account is deleted', function () {
    $admin = platformPerson(true);

    Fx::db()->table('users')->where('id', $admin['id'])->delete();

    expect(Fx::db()->table('platform_admins')->where('user_id', $admin['id'])->count())->toBe(0);
})->group('auth', 'admin', 'db');

it('puts every route under /admin behind the platform-admin middleware and none of them behind tenant', function () {
    $violations = [];
    $found = 0;

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/admin/')) {
            continue;
        }

        $found++;
        $middleware = $route->gatherMiddleware();
        foreach (['platform.admin', 'human'] as $required) {
            if (! in_array($required, $middleware, true)) {
                $violations[] = "{$route->uri()} lacks {$required}";
            }
        }
        if (in_array('tenant', $middleware, true)) {
            $violations[] = "{$route->uri()} runs inside a tenant";
        }
    }

    expect($violations)->toBe([])->and($found)->toBeGreaterThan(0);
})->group('auth', 'admin', 'rbac');
