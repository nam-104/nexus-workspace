<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-15 (step 15.1): GET /members (the people of a workspace, with their roles) and GET /permissions (the catalog a
// role can be given), over real HTTP.

const MEMBERS = '/api/v1/members';
const PERMISSIONS = '/api/v1/permissions';

/** A workspace with its built-in roles. */
function memberListWorkspace(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());

    return $tenant;
}

function memberListRole(string $tenant, string $code): string
{
    return (string) Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', $code)->value('id');
}

/**
 * A member of the workspace, with the given roles (codes), and the token of their phone.
 *
 * @param  list<string>  $roles
 * @param  array<string, mixed>  $user  attributes of the account (name, e-mail)
 * @return array{0: string, 1: string} user id, token
 */
function memberListPerson(string $tenant, array $roles = [], bool $owner = false, string $status = 'ACTIVE', array $user = []): array
{
    $account = User::factory()->state($user + ['password_hash' => 'password'])->create();
    $membership = Fx::membership($tenant, $account->id, $status);
    Fx::db()->table('tenant_users')->where('id', $membership)->update(['is_owner' => $owner]);
    foreach ($roles as $code) {
        Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $account->id, 'role_id' => memberListRole($tenant, $code)]);
    }
    $token = (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $account->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');

    return [(string) $account->id, $token];
}

/** @return TestResponse<Response> */
function memberListGet(string $token, string $tenant, string $uri): TestResponse
{
    return Http::send('GET', $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant]);
}

/**
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function memberListEmails(TestResponse $response): array
{
    return array_values(array_map(fn (array $member) => (string) $member['email'], (array) $response->json('data')));
}

it('lists the members with who they are, their status, whether they own the workspace and their roles', function () {
    $tenant = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member']);
    [$ownerId] = memberListPerson($tenant, [], true, user: ['full_name' => 'Olivia Owner', 'email' => 'olivia@acme.test']);
    [$hrId] = memberListPerson($tenant, ['admin', 'member'], user: ['full_name' => 'Hana Admin', 'email' => 'hana@acme.test']);

    $response = memberListGet($viewer, $tenant, MEMBERS)->assertOk();
    $byId = collect((array) $response->json('data'))->keyBy('id');

    expect($response->json('meta'))->toBe(['current_page' => 1, 'per_page' => 20, 'total' => 3])
        ->and(array_keys($byId[$ownerId]))->toBe(['id', 'full_name', 'email', 'membership_status', 'suspension_reason', 'is_owner', 'employee_id', 'roles', 'joined_at'])
        ->and([$byId[$ownerId]['full_name'], $byId[$ownerId]['email'], $byId[$ownerId]['is_owner'], $byId[$ownerId]['roles'], $byId[$ownerId]['membership_status']])
        ->toBe(['Olivia Owner', 'olivia@acme.test', true, [], 'ACTIVE'])
        ->and($byId[$hrId]['is_owner'])->toBeFalse()
        ->and(array_column($byId[$hrId]['roles'], 'code'))->toBe(['admin', 'member'])
        ->and(array_keys($byId[$hrId]['roles'][0]))->toBe(['id', 'name', 'code'])
        ->and($byId[$hrId]['joined_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T/');
})->group('auth', 'tenant');

it('shows nothing but the profile of the membership: no phone, no password hash, no employee data (only the id of the employee record)', function () {
    $tenant = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member']);

    $member = (array) memberListGet($viewer, $tenant, MEMBERS)->assertOk()->json('data.0');

    expect(array_keys($member))->toBe(['id', 'full_name', 'email', 'membership_status', 'suspension_reason', 'is_owner', 'employee_id', 'roles', 'joined_at']);
})->group('auth', 'tenant', 'sec');

it('is for people with member.view only', function () {
    $tenant = memberListWorkspace();
    [, $noRole] = memberListPerson($tenant);
    [, $member] = memberListPerson($tenant, ['member']);

    Http::send('GET', MEMBERS, ['X-Tenant-ID' => $tenant])->assertUnauthorized();
    memberListGet($noRole, $tenant, MEMBERS)->assertForbidden();
    memberListGet($member, $tenant, MEMBERS)->assertOk();
})->group('auth', 'rbac', 'tenant');

it('lists the people of this workspace only, with only the roles they hold here', function () {
    $tenant = memberListWorkspace();
    $other = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member']);
    [$shared] = memberListPerson($tenant, ['member'], user: ['email' => 'shared@acme.test']);
    memberListPerson($other, ['admin'], user: ['email' => 'elsewhere@other.test']);
    Fx::membership($other, $shared);
    Fx::db()->table('user_roles')->insert(['tenant_id' => $other, 'user_id' => $shared, 'role_id' => memberListRole($other, 'admin')]);

    $response = memberListGet($viewer, $tenant, MEMBERS)->assertOk();
    $roles = collect((array) $response->json('data'))->firstWhere('id', $shared)['roles'];

    expect(memberListEmails($response))->not->toContain('elsewhere@other.test')
        ->and($response->json('meta.total'))->toBe(2)
        ->and(array_column($roles, 'code'))->toBe(['member']);

    // Another workspace's role id finds nobody here, whatever that role's holders are there.
    expect(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?filter[role_id]='.memberListRole($other, 'admin'))))->toBe([]);
})->group('auth', 'tenant', 'sec');

it('leaves out the people who were removed from the workspace', function () {
    $tenant = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member']);
    [$gone] = memberListPerson($tenant, user: ['email' => 'gone@acme.test']);
    Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $gone)->update(['deleted_at' => now()]);

    expect(memberListEmails(memberListGet($viewer, $tenant, MEMBERS)))->not->toContain('gone@acme.test');
})->group('auth', 'tenant');

it('filters by status and by role, and the two together', function () {
    $tenant = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member'], user: ['email' => 'viewer@acme.test']);
    memberListPerson($tenant, ['admin'], user: ['email' => 'active-admin@acme.test']);
    memberListPerson($tenant, ['admin'], status: 'INVITED', user: ['email' => 'invited-admin@acme.test']);
    memberListPerson($tenant, [], status: 'SUSPENDED', user: ['email' => 'suspended@acme.test']);
    $admin = memberListRole($tenant, 'admin');

    expect(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?filter[membership_status]=INVITED')))->toBe(['invited-admin@acme.test'])
        ->and(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?filter[membership_status]=SUSPENDED')))->toBe(['suspended@acme.test'])
        ->and(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?filter[role_id]='.$admin.'&sort=created_at')))->toBe(['active-admin@acme.test', 'invited-admin@acme.test'])
        ->and(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?filter[role_id]='.$admin.'&filter[membership_status]=ACTIVE')))->toBe(['active-admin@acme.test']);
})->group('auth', 'tenant');

it('searches names and e-mail addresses, whatever the case, and treats the text as plain text', function () {
    $tenant = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member'], user: ['full_name' => 'Viewer Person', 'email' => 'viewer@acme.test']);
    memberListPerson($tenant, user: ['full_name' => 'Binh Tran', 'email' => 'b.tran@acme.test']);
    memberListPerson($tenant, user: ['full_name' => 'Chi 100% Le', 'email' => 'chi_le@acme.test']);
    memberListPerson($tenant, ['admin'], user: ['full_name' => 'Binh Admin', 'email' => 'admin@acme.test']);
    $search = fn (string $text, string $more = '') => memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?sort=created_at&search='.urlencode($text).$more));

    expect($search('BINH'))->toBe(['b.tran@acme.test', 'admin@acme.test'])
        ->and($search('tran@acme'))->toBe(['b.tran@acme.test'])
        ->and($search('100%'))->toBe(['chi_le@acme.test'])
        // % and _ are not wildcards: "_" matches the one address that has an underscore, not every character.
        ->and($search('%'))->toBe(['chi_le@acme.test'])
        ->and($search('_'))->toBe(['chi_le@acme.test'])
        ->and($search('nobody-called-this'))->toBe([])
        ->and($search('  ', ''))->toHaveCount(4)
        ->and($search('binh', '&filter[role_id]='.memberListRole($tenant, 'admin')))->toBe(['admin@acme.test']);
})->group('auth', 'tenant');

it('never finds a person of another workspace, even with the same name and e-mail text', function () {
    $tenant = memberListWorkspace();
    $other = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member'], user: ['full_name' => 'Viewer Person', 'email' => 'viewer@acme.test']);
    memberListPerson($tenant, ['admin'], user: ['full_name' => 'Dana Here', 'email' => 'dana.here@acme.test']);
    memberListPerson($other, ['admin'], user: ['full_name' => 'Dana There', 'email' => 'dana.there@other.test']);
    $admin = memberListRole($tenant, 'admin');

    expect(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?search=dana')))->toBe(['dana.here@acme.test'])
        ->and(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?search=other.test')))->toBe([])
        ->and(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?search=dana&filter[role_id]='.$admin)))->toBe(['dana.here@acme.test'])
        ->and(memberListGet($viewer, $tenant, MEMBERS.'?search=dana')->json('meta.total'))->toBe(1);
})->group('auth', 'tenant', 'sec');

it('searches with one or two characters, which no trigram index can serve, and finds the same people', function () {
    $tenant = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member'], user: ['full_name' => 'Viewer Person', 'email' => 'viewer@acme.test']);
    memberListPerson($tenant, user: ['full_name' => 'Zed Quill', 'email' => 'zq@acme.test']);

    expect(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?sort=created_at&search=z')))->toBe(['zq@acme.test'])
        ->and(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?sort=created_at&search=zq')))->toBe(['zq@acme.test'])
        ->and(memberListEmails(memberListGet($viewer, $tenant, MEMBERS.'?sort=created_at&search=ZQ@')))->toBe(['zq@acme.test']);
})->group('auth', 'tenant');

it('lets the application role search names and e-mail addresses through the trigram indexes', function () {
    $plans = DB::transaction(function () {
        // A few rows would send the planner to a sequential scan whatever indexes exist: ask for the index plan.
        DB::statement('set local enable_seqscan = off');
        $plan = fn (string $column) => implode("\n", array_map(fn ($row) => (string) ((array) $row)['QUERY PLAN'], DB::select("explain select id from users where {$column} ilike '%abcd%'")));

        return [$plan('full_name'), $plan('email')];
    });

    expect($plans[0])->toContain('idx_users_full_name_trgm')
        ->and($plans[1])->toContain('idx_users_email_trgm');
})->group('auth', 'db');

it('pages the list, 20 by default and at most 100, newest first unless asked otherwise', function () {
    $tenant = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member']);
    foreach (range(1, 24) as $i) {
        memberListPerson($tenant, user: ['email' => "p{$i}@acme.test"]);
    }

    $first = memberListGet($viewer, $tenant, MEMBERS)->assertOk();
    $second = memberListGet($viewer, $tenant, MEMBERS.'?page=2')->assertOk();
    $capped = memberListGet($viewer, $tenant, MEMBERS.'?per_page=1000')->assertOk();

    expect(count((array) $first->json('data')))->toBe(20)
        ->and($first->json('meta'))->toBe(['current_page' => 1, 'per_page' => 20, 'total' => 25])
        ->and(count((array) $second->json('data')))->toBe(5)
        ->and(array_intersect(memberListEmails($first), memberListEmails($second)))->toBe([])
        ->and($capped->json('meta.per_page'))->toBe(100);
})->group('auth', 'tenant');

it('refuses what it does not understand, with a 422 that names the field', function (string $query, string $field) {
    $tenant = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member']);

    $response = memberListGet($viewer, $tenant, MEMBERS.$query)->assertUnprocessable();

    expect($response->json('error.code'))->toBe('validation_failed')
        ->and(array_keys((array) $response->json('error.details.fields')))->toContain($field);
})->with([
    'a role that is not an id' => ['?filter[role_id]=admin', 'filter.role_id'],
    'a filter that does not exist' => ['?filter[email]=a@b.c', 'filter'],
    'a sort that does not exist' => ['?sort=full_name', 'sort'],
    'a page of zero' => ['?page=0', 'page'],
    'a search that is not text' => ['?search[]=a', 'search'],
    'a search that is too long' => ['?search='.'x1234567890123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890', 'search'],
])->group('auth', 'tenant');

it('reads the page with a constant number of queries, however many members there are', function () {
    // Sanctum writes last_used_at once per second of the clock: a frozen clock keeps that write out of the count.
    Carbon::setTestNow(Carbon::now());
    $tenant = memberListWorkspace();
    [, $viewer] = memberListPerson($tenant, ['member']);
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $queries = function () use ($viewer, $tenant, &$log): array {
        $before = count($log);
        memberListGet($viewer, $tenant, MEMBERS.'?per_page=100')->assertOk();

        // The same statements whatever the length of an IN list: only the number of placeholders grows with the page.
        return array_map(fn (string $sql) => (string) preg_replace('/\(\?(, \?)*\)/', '(?)', $sql), array_slice($log, $before));
    };

    $queries();
    $few = $queries();
    foreach (range(1, 12) as $i) {
        memberListPerson($tenant, ['member'], user: ['email' => "q{$i}@acme.test"]);
    }
    $many = $queries();

    Carbon::setTestNow();

    expect($many)->toBe($few);
})->group('auth', 'tenant');

it('lists the whole catalog of permissions, grouped by module, to people who may view roles', function () {
    $tenant = memberListWorkspace();
    [, $admin] = memberListPerson($tenant, ['admin']);

    $response = memberListGet($admin, $tenant, PERMISSIONS.'?per_page=100')->assertOk();
    $permissions = collect((array) $response->json('data'));

    expect($response->json('meta.total'))->toBe(count(PermissionCatalog::all()))
        ->and($permissions->pluck('code')->sort()->values()->all())->toBe(collect(PermissionCatalog::codes())->sort()->values()->all())
        ->and(array_keys((array) $permissions[0]))->toBe(['code', 'module', 'description', 'scoped', 'allowed_scopes'])
        ->and($permissions->pluck('module')->all())->toBe($permissions->pluck('module')->sort()->values()->all());

    $employeeView = $permissions->firstWhere('code', 'employee.view');
    $roleView = $permissions->firstWhere('code', 'role.view');
    expect([$employeeView['scoped'], $employeeView['allowed_scopes']])->toBe([true, ['OWN', 'TEAM', 'DEPARTMENT', 'TENANT']])
        ->and([$roleView['scoped'], $roleView['allowed_scopes']])->toBe([false, ['TENANT']]);
})->group('auth', 'rbac', 'tenant');

it('keeps the catalog for people with role.view, and does not list a permission that left it', function () {
    $tenant = memberListWorkspace();
    [, $admin] = memberListPerson($tenant, ['admin']);
    [, $member] = memberListPerson($tenant, ['member']);

    Http::send('GET', PERMISSIONS, ['X-Tenant-ID' => $tenant])->assertUnauthorized();
    memberListGet($member, $tenant, PERMISSIONS)->assertForbidden();

    $id = Fx::db()->table('permissions')->where('action', 'audit.view')->value('id');
    Fx::db()->table('permissions')->where('id', $id)->update(['deprecated_at' => now()]);

    try {
        $codes = array_column((array) memberListGet($admin, $tenant, PERMISSIONS.'?per_page=100')->assertOk()->json('data'), 'code');
    } finally {
        Fx::db()->table('permissions')->where('id', $id)->update(['deprecated_at' => null]);
    }

    expect($codes)->not->toContain('audit.view')->and($codes)->toContain('role.view');
})->group('auth', 'rbac', 'tenant');

it('sorts and pages the catalog like every other list, and refuses a sort it does not know', function () {
    $tenant = memberListWorkspace();
    [, $admin] = memberListPerson($tenant, ['admin']);

    $descending = array_column((array) memberListGet($admin, $tenant, PERMISSIONS.'?per_page=100&sort=-code')->assertOk()->json('data'), 'code');
    $page = memberListGet($admin, $tenant, PERMISSIONS.'?per_page=5&page=2&sort=code')->assertOk();

    expect($descending)->toBe(collect($descending)->sortDesc()->values()->all())
        ->and(count((array) $page->json('data')))->toBe(5)
        ->and($page->json('meta.current_page'))->toBe(2);
    memberListGet($admin, $tenant, PERMISSIONS.'?sort=description')->assertUnprocessable();
})->group('auth', 'tenant');
