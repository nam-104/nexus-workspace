<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P1-12, step 12.2: each sensitive action leaves one audit entry, with who, where, what and the values before and
// after; an action that fails leaves none, and no secret ever reaches the log.

/**
 * A workspace with its built-in roles and an owner signed in on a phone.
 *
 * @return array{tenant: string, owner: string, headers: array<string, string>}
 */
function auditWorkspace(): array
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    $owner = ScopeFixtures::person($tenant, null, []);
    Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $owner->id)->update(['is_owner' => true]);

    return ['tenant' => $tenant, 'owner' => (string) $owner->id, 'headers' => ['Authorization' => 'Bearer '.ScopeFixtures::token($owner), 'X-Tenant-ID' => $tenant]];
}

/**
 * Entries of one action, oldest first, with their values decoded (JSONB keeps its own key order: compare with toEqual).
 *
 * @return list<array{tenant_id: string|null, actor_id: string|null, resource_type: string|null, resource_id: string|null, old_values: mixed, new_values: mixed, ip_address: string|null}>
 */
function auditEntries(string $action): array
{
    $entries = [];
    foreach (Fx::db()->table('audit_logs')->where('action', $action)->orderBy('id')->get() as $row) {
        $entries[] = [
            'tenant_id' => $row->tenant_id,
            'actor_id' => $row->actor_id,
            'resource_type' => $row->resource_type,
            'resource_id' => $row->resource_id,
            'old_values' => $row->old_values === null ? null : json_decode((string) $row->old_values, true),
            'new_values' => $row->new_values === null ? null : json_decode((string) $row->new_values, true),
            'ip_address' => $row->ip_address,
        ];
    }

    return $entries;
}

/**
 * The one entry of an action.
 *
 * @return array{tenant_id: string|null, actor_id: string|null, resource_type: string|null, resource_id: string|null, old_values: mixed, new_values: mixed, ip_address: string|null}
 */
function auditEntry(string $action): array
{
    $entries = auditEntries($action);
    expect($entries)->toHaveCount(1, "one {$action} entry");

    return $entries[0];
}

it('records the life of a role: created, renamed, given permissions, deleted', function () {
    $ws = auditWorkspace();

    $id = (string) Http::send('POST', '/api/v1/roles', $ws['headers'], ['name' => 'HR', 'code' => 'hr'])->assertCreated()->json('data.id');
    Http::send('PATCH', "/api/v1/roles/{$id}", $ws['headers'], ['name' => 'People'])->assertOk();
    Http::send('PUT', "/api/v1/roles/{$id}/permissions", $ws['headers'], ['permissions' => [['code' => 'employee.view', 'data_scope' => 'DEPARTMENT'], ['code' => 'role.view']]])->assertOk();
    Http::send('PUT', "/api/v1/roles/{$id}/permissions", $ws['headers'], ['permissions' => [['code' => 'role.view']]])->assertOk();
    Http::send('DELETE', "/api/v1/roles/{$id}", $ws['headers'])->assertNoContent();

    $created = auditEntry('role.created');
    $renamed = auditEntry('role.renamed');
    $grants = auditEntries('role.permissions_replaced');
    $deleted = auditEntry('role.deleted');

    expect([$created['tenant_id'], $created['actor_id'], $created['resource_type'], $created['resource_id']])->toBe([$ws['tenant'], $ws['owner'], 'role', $id])
        ->and($created['new_values'])->toEqual(['name' => 'HR', 'code' => 'hr'])
        ->and($created['ip_address'])->not->toBeNull()
        ->and([$renamed['old_values'], $renamed['new_values']])->toBe([['name' => 'HR'], ['name' => 'People']])
        ->and($grants)->toHaveCount(2)
        ->and($grants[0]['old_values'])->toBe(['permissions' => []])
        ->and($grants[0]['new_values'])->toEqual(['permissions' => ['employee.view' => 'DEPARTMENT', 'role.view' => 'TENANT']])
        ->and($grants[1]['old_values'])->toEqual(['permissions' => ['employee.view' => 'DEPARTMENT', 'role.view' => 'TENANT']])
        ->and($grants[1]['new_values'])->toEqual(['permissions' => ['role.view' => 'TENANT']])
        ->and($deleted['resource_id'])->toBe($id)
        ->and($deleted['old_values'])->toEqual(['name' => 'People', 'code' => 'hr']);
})->group('auth', 'audit', 'rbac');

it('records who got which roles, before and after', function () {
    $ws = auditWorkspace();
    $member = ScopeFixtures::person($ws['tenant'], null, []);
    $roles = fn (string ...$codes) => array_map(fn (string $code) => (string) Fx::db()->table('roles')->where('tenant_id', $ws['tenant'])->where('code', $code)->value('id'), $codes);

    Http::send('PUT', "/api/v1/members/{$member->id}/roles", $ws['headers'], ['roles' => $roles('member', 'admin')])->assertOk();
    Http::send('PUT', "/api/v1/members/{$member->id}/roles", $ws['headers'], ['roles' => $roles('member')])->assertOk();

    $entries = auditEntries('member.roles_replaced');
    expect($entries)->toHaveCount(2)
        ->and($entries[0]['resource_id'])->toBe((string) $member->id)
        ->and([$entries[0]['old_values'], $entries[0]['new_values']])->toBe([['roles' => []], ['roles' => ['admin', 'member']]])
        ->and([$entries[1]['old_values'], $entries[1]['new_values']])->toBe([['roles' => ['admin', 'member']], ['roles' => ['member']]]);
})->group('auth', 'audit', 'rbac');

it('records nothing for an action that is refused or fails', function () {
    $ws = auditWorkspace();
    $member = ScopeFixtures::person($ws['tenant'], null, ['employee.view' => 'OWN']);
    $memberHeaders = ['Authorization' => 'Bearer '.ScopeFixtures::token($member), 'X-Tenant-ID' => $ws['tenant']];
    $admin = (string) Fx::db()->table('roles')->where('tenant_id', $ws['tenant'])->where('code', 'admin')->value('id');

    Http::send('POST', '/api/v1/roles', $ws['headers'], ['name' => 'HR', 'code' => 'hr'])->assertCreated();
    Http::send('POST', '/api/v1/roles', $ws['headers'], ['name' => 'HR again', 'code' => 'hr'])->assertConflict();
    Http::send('POST', '/api/v1/roles', $memberHeaders, ['name' => 'Mine', 'code' => 'mine'])->assertForbidden();
    Http::send('DELETE', "/api/v1/roles/{$admin}", $ws['headers'])->assertConflict();
    Http::send('PUT', "/api/v1/members/{$ws['owner']}/roles", $ws['headers'], ['roles' => []])->assertForbidden();

    // The sign-ins of the set-up leave their own entries (device_token.created); besides those, the one role.
    expect(Fx::db()->table('audit_logs')->where('action', 'not like', 'device_token.%')->pluck('action')->all())->toBe(['role.created']);
})->group('auth', 'audit', 'rbac');

it('records integration tokens given and taken back, never their secret', function () {
    $ws = auditWorkspace();

    $issued = Http::send('POST', '/api/v1/integration-tokens', $ws['headers'], ['name' => 'ERP', 'abilities' => ['*']])->assertCreated();
    $id = (string) $issued->json('data.id');
    Http::send('DELETE', "/api/v1/integration-tokens/{$id}", $ws['headers'])->assertNoContent();

    $created = auditEntry('integration_token.created');
    $values = (array) $created['new_values'];
    $secret = explode('|', (string) $issued->json('data.token'))[1];

    expect([$created['tenant_id'], $created['actor_id'], $created['resource_id']])->toBe([$ws['tenant'], $ws['owner'], $id])
        ->and([$values['name'] ?? null, $values['abilities'] ?? null])->toBe(['ERP', ['*']])
        ->and(auditEntry('integration_token.revoked')['old_values'])->toBe(['name' => 'ERP'])
        ->and(Fx::db()->table('audit_logs')->whereRaw('new_values::text like ?', ['%'.$secret.'%'])->count())->toBe(0);
})->group('auth', 'audit', 'sec');

it('records phone sign-ins and sign-outs without a workspace, never the token', function () {
    $user = ScopeFixtures::person(Fx::tenant(), null, []);

    $issued = Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel'])->assertCreated();
    $id = (string) $issued->json('data.id');
    Http::send('DELETE', "/api/v1/auth/tokens/{$id}", ['Authorization' => 'Bearer '.$issued->json('data.token')])->assertNoContent();

    $created = auditEntry('device_token.created');
    $revoked = auditEntry('device_token.revoked');
    $secret = explode('|', (string) $issued->json('data.token'))[1];

    expect([$created['tenant_id'], $created['resource_id']])->toBe([null, $id])
        ->and($created['new_values'])->toEqual(['user_id' => (string) $user->id, 'name' => 'Pixel'])
        ->and([$revoked['tenant_id'], $revoked['actor_id'], $revoked['old_values']])->toBe([null, (string) $user->id, ['user_id' => (string) $user->id]])
        ->and(Fx::db()->table('audit_logs')->whereRaw('new_values::text like ?', ['%'.$secret.'%'])->count())->toBe(0);
})->group('auth', 'audit', 'sec');

it('records a lockout once, when the limit is reached, without a workspace', function () {
    $user = ScopeFixtures::person(Fx::tenant(), null, []);
    $limit = (int) config('auth.login_throttle.per_account_and_ip');
    $fail = fn () => Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'wrong', 'device_name' => 'Pixel'], server: ['REMOTE_ADDR' => '203.0.113.50']);

    foreach (range(1, $limit - 1) as $attempt) {
        $fail()->assertUnprocessable();
    }
    expect(auditEntries('auth.lockout'))->toHaveCount(0);

    $fail()->assertUnprocessable();
    $fail()->assertTooManyRequests();
    $fail()->assertTooManyRequests();

    $lockout = auditEntry('auth.lockout');
    expect([$lockout['tenant_id'], $lockout['actor_id'], $lockout['ip_address']])->toBe([null, null, '203.0.113.50'])
        ->and($lockout['new_values'])->toEqual(['email' => $user->email, 'limit' => 'per_account_and_ip']);
})->group('auth', 'audit', 'sec');

it('records a lockout of an address that tries many accounts, without naming any of them', function () {
    $limit = (int) config('auth.login_throttle.per_ip');
    $fail = fn (int $i) => Http::send('POST', '/api/v1/auth/tokens', [], ['email' => "nobody{$i}@example.test", 'password' => 'wrong', 'device_name' => 'Pixel'], server: ['REMOTE_ADDR' => '203.0.113.60']);

    foreach (range(1, $limit) as $i) {
        $fail($i)->assertUnprocessable();
    }
    $fail($limit + 1)->assertTooManyRequests();

    $lockout = auditEntry('auth.lockout');
    expect([$lockout['tenant_id'], $lockout['ip_address']])->toBe([null, '203.0.113.60'])
        ->and($lockout['new_values'])->toBe(['limit' => 'per_ip']);
})->group('auth', 'audit', 'sec');

it('records the life of a department: created, renamed, moved, deleted, each by the person who did it', function () {
    $ws = auditWorkspace();
    $uri = '/api/v1/departments';

    $root = (string) Http::send('POST', $uri, $ws['headers'], ['name' => 'Head office', 'code' => 'HQ'])->assertCreated()->json('data.id');
    $sales = (string) Http::send('POST', $uri, $ws['headers'], ['name' => 'Sales', 'code' => 'SALES', 'parent_id' => $root])->assertCreated()->json('data.id');
    Http::send('PATCH', "{$uri}/{$sales}", $ws['headers'], ['name' => 'Sales team', 'code' => 'SALES2'])->assertOk();
    Http::send('POST', "{$uri}/{$sales}/move", $ws['headers'], ['parent_id' => null])->assertOk();
    Http::send('DELETE', "{$uri}/{$sales}", $ws['headers'])->assertNoContent();

    $created = auditEntries('department.created');
    $updated = auditEntry('department.updated');
    $moved = auditEntry('department.moved');
    $deleted = auditEntry('department.deleted');

    expect($created)->toHaveCount(2)
        ->and($created[1]['new_values'])->toEqual(['name' => 'Sales', 'code' => 'SALES', 'parent_id' => $root])
        ->and($updated['old_values'])->toEqual(['name' => 'Sales', 'code' => 'SALES'])
        ->and($updated['new_values'])->toEqual(['name' => 'Sales team', 'code' => 'SALES2'])
        ->and($moved['old_values'])->toEqual(['parent_id' => $root])
        ->and($moved['new_values'])->toEqual(['parent_id' => null])
        ->and($deleted['old_values'])->toEqual(['name' => 'Sales team', 'code' => 'SALES2', 'parent_id' => null]);
    foreach ([...$created, $updated, $moved, $deleted] as $entry) {
        expect([$entry['tenant_id'], $entry['actor_id'], $entry['resource_type']])->toBe([$ws['tenant'], $ws['owner'], 'department']);
    }
    expect([$updated['resource_id'], $moved['resource_id'], $deleted['resource_id']])->toBe([$sales, $sales, $sales]);
})->group('auth', 'audit');

it('leaves no audit entry for a department change that fails', function () {
    $ws = auditWorkspace();
    $uri = '/api/v1/departments';
    $root = (string) Http::send('POST', $uri, $ws['headers'], ['name' => 'Head office', 'code' => 'HQ'])->assertCreated()->json('data.id');
    $child = (string) Http::send('POST', $uri, $ws['headers'], ['name' => 'Sales', 'code' => 'SALES', 'parent_id' => $root])->assertCreated()->json('data.id');

    Http::send('POST', $uri, $ws['headers'], ['name' => 'Again', 'code' => 'HQ'])->assertStatus(409);
    Http::send('POST', "{$uri}/{$root}/move", $ws['headers'], ['parent_id' => $child])->assertStatus(422);
    Http::send('DELETE', "{$uri}/{$root}", $ws['headers'])->assertStatus(409);
    Http::send('PATCH', "{$uri}/{$child}", $ws['headers'], ['code' => 'HQ'])->assertStatus(409);

    expect(auditEntries('department.created'))->toHaveCount(2)
        ->and(auditEntries('department.updated'))->toBe([])
        ->and(auditEntries('department.moved'))->toBe([])
        ->and(auditEntries('department.deleted'))->toBe([]);
})->group('auth', 'audit');
