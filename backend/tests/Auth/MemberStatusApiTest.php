<?php

use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-11, step 11.1: POST /api/v1/members/{user}/suspend and /reactivate through the HTTP API, as a person with a phone
// token: what a suspension does to the member and to what they made, what it leaves alone, and when letting a member back is
// refused. The suspension an employee leaving makes is P2-07 (EmployeeOffboardingTest); here is the one made by hand.

/**
 * Workspace A, a person who may change members, and a member of A (also of B) with a phone and an integration token made in
 * each workspace; somebody else made one in A as well.
 *
 * @param  array<string, string>  $grants  what the person who changes members holds: permission => scope
 * @return array{a: string, b: string, actor: string, actorToken: string, member: string, phone: string, tokens: array<string, string>}
 */
function mstatusWorld(array $grants = ['member.update' => 'TENANT']): array
{
    $a = Fx::tenant();
    $b = Fx::tenant();
    $actor = ScopeFixtures::person($a, null, $grants);
    $member = ScopeFixtures::person($a, null, []);
    Fx::membership($b, (string) $member->id, 'ACTIVE');
    $someone = (string) ScopeFixtures::person($a, null, [])->id;

    return [
        'a' => $a, 'b' => $b, 'actor' => (string) $actor->id, 'actorToken' => ScopeFixtures::token($actor),
        'member' => (string) $member->id, 'phone' => ScopeFixtures::token($member),
        'tokens' => [
            'memberA' => Fx::integrationToken($a, 'Member A', (string) $member->id, 'secret-ma').'|secret-ma',
            'memberB' => Fx::integrationToken($b, 'Member B', (string) $member->id, 'secret-mb').'|secret-mb',
            'someoneA' => Fx::integrationToken($a, 'Someone A', $someone, 'secret-sa').'|secret-sa',
        ],
    ];
}

/**
 * @param  array{a: string, actorToken: string, member: string}  $w
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function mstatusCall(array $w, string $action, ?string $user = null, array $body = [], ?string $token = null): TestResponse
{
    $headers = ['X-Tenant-ID' => $w['a']] + ($token === '' ? [] : ['Authorization' => 'Bearer '.($token ?? $w['actorToken'])]);

    return Http::send('POST', '/api/v1/members/'.($user ?? $w['member']).'/'.$action, $headers, $body);
}

/**
 * The status of the answer the member's phone gets from workspace $tenant.
 *
 * @param  array{phone: string}  $w
 */
function mstatusPhone(array $w, string $tenant): int
{
    return Http::send('GET', '/api/v1/me/permissions', ['Authorization' => 'Bearer '.$w['phone'], 'X-Tenant-ID' => $tenant])->getStatusCode();
}

function mstatusToken(string $token): int
{
    return Http::send('GET', '/api/v1/ping-tenant', ['Authorization' => 'Bearer '.$token])->getStatusCode();
}

/** @return array{status: string, reason: string|null} */
function mstatusRow(string $tenant, string $user): array
{
    $row = Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user)->sole();

    return ['status' => $row->status, 'reason' => $row->suspension_reason];
}

/** @return array<string, mixed>|null */
function mstatusAudit(string $tenant, string $action, string $column): ?array
{
    $value = Fx::db()->table('audit_logs')->where('tenant_id', $tenant)->where('action', $action)->orderByDesc('created_at')->value($column);

    return $value === null ? null : json_decode((string) $value, true);
}

it('suspends an active member: out of this workspace at once, still in the other, and the tokens they made revoked', function () {
    $w = mstatusWorld();
    expect(mstatusPhone($w, $w['a']))->toBe(200)->and(mstatusPhone($w, $w['b']))->toBe(200)
        ->and(array_map('mstatusToken', $w['tokens']))->toBe(['memberA' => 200, 'memberB' => 200, 'someoneA' => 200]);

    $response = mstatusCall($w, 'suspend', null, ['reason' => 'Away without notice'])->assertOk();

    expect($response->json('data'))->toBe(['user_id' => $w['member'], 'membership_status' => 'SUSPENDED', 'suspension_reason' => null])
        // The next request of the same phone is refused here, and answered as before in the other workspace.
        ->and(mstatusPhone($w, $w['a']))->toBe(403)
        ->and(Http::send('GET', '/api/v1/me/permissions', ['Authorization' => 'Bearer '.$w['phone'], 'X-Tenant-ID' => $w['a']])->json('error.code'))->toBe('not_a_member')
        ->and(mstatusPhone($w, $w['b']))->toBe(200)
        // What the member made here is gone; what they made in the other workspace and what somebody else made here are not.
        ->and(array_map('mstatusToken', $w['tokens']))->toBe(['memberA' => 401, 'memberB' => 200, 'someoneA' => 200])
        // A suspension by hand names no reason in the row (only an employee leaving does), and touches nothing else.
        ->and(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'SUSPENDED', 'reason' => null])
        ->and(mstatusRow($w['b'], $w['member']))->toBe(['status' => 'ACTIVE', 'reason' => null])
        ->and(Fx::db()->table('users')->where('id', $w['member'])->value('status'))->toBe('ACTIVE')
        ->and(Fx::db()->table('audit_logs')->where('action', 'member.suspended')->value('resource_id'))->toBe(Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $w['member'])->value('id'))
        ->and(mstatusAudit($w['a'], 'member.suspended', 'old_values'))->toEqual(['status' => 'ACTIVE'])
        ->and(mstatusAudit($w['a'], 'member.suspended', 'new_values'))->toEqual(['status' => 'SUSPENDED', 'reason' => 'manual', 'note' => 'Away without notice', 'revoked_count' => 1])
        ->and(Fx::db()->table('audit_logs')->where('tenant_id', $w['a'])->where('action', 'integration_token.revoked')->count())->toBe(1);
})->group('auth', 'tenant', 'sec');

it('records no note when none is given, and refuses one over 500 characters before it touches anything', function () {
    $w = mstatusWorld();

    mstatusCall($w, 'suspend', null, ['reason' => str_repeat('x', 501)])->assertStatus(422)->assertJsonPath('error.details.fields.reason.0', fn ($message) => is_string($message));
    expect(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'ACTIVE', 'reason' => null])
        ->and(mstatusToken($w['tokens']['memberA']))->toBe(200);

    mstatusCall($w, 'suspend')->assertOk();
    expect(mstatusAudit($w['a'], 'member.suspended', 'new_values'))->toEqual(['status' => 'SUSPENDED', 'reason' => 'manual', 'revoked_count' => 1]);
})->group('auth', 'tenant');

it('refuses the owner of the workspace, the person themselves, a member who has not accepted, and one suspended already, changing nothing', function () {
    $w = mstatusWorld();
    Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $w['member'])->update(['is_owner' => true]);

    mstatusCall($w, 'suspend')->assertStatus(409)->assertJsonPath('error.code', 'owner_cannot_be_suspended');
    expect(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'ACTIVE', 'reason' => null])
        ->and(mstatusToken($w['tokens']['memberA']))->toBe(200);

    mstatusCall($w, 'suspend', $w['actor'])->assertStatus(409)->assertJsonPath('error.code', 'cannot_suspend_yourself');
    expect(mstatusRow($w['a'], $w['actor'])['status'])->toBe('ACTIVE');

    $invited = Fx::user();
    Fx::membership($w['a'], $invited, 'INVITED');
    mstatusCall($w, 'suspend', $invited)->assertStatus(409)->assertJsonPath('error.code', 'member_not_active');
    expect(mstatusRow($w['a'], $invited)['status'])->toBe('INVITED');

    $suspended = Fx::user();
    Fx::membership($w['a'], $suspended, 'SUSPENDED');
    mstatusCall($w, 'suspend', $suspended)->assertStatus(409)->assertJsonPath('error.code', 'member_already_suspended');

    expect(Fx::db()->table('audit_logs')->where('tenant_id', $w['a'])->where('action', 'member.suspended')->count())->toBe(0);
})->group('auth', 'tenant', 'sec');

it('lets a suspended member back: in again with their roles, the revoked tokens still revoked, audited', function () {
    $w = mstatusWorld();
    mstatusCall($w, 'suspend')->assertOk();
    expect(mstatusPhone($w, $w['a']))->toBe(403);

    $response = mstatusCall($w, 'reactivate')->assertOk();

    expect($response->json('data'))->toBe(['user_id' => $w['member'], 'membership_status' => 'ACTIVE', 'suspension_reason' => null])
        ->and(mstatusPhone($w, $w['a']))->toBe(200)
        ->and(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'ACTIVE', 'reason' => null])
        // The token that was revoked stays revoked: a new one has to be made.
        ->and(mstatusToken($w['tokens']['memberA']))->toBe(401)
        ->and(mstatusAudit($w['a'], 'member.reactivated', 'old_values'))->toEqual(['status' => 'SUSPENDED', 'reason' => 'manual'])
        ->and(mstatusAudit($w['a'], 'member.reactivated', 'new_values'))->toEqual(['status' => 'ACTIVE']);
})->group('auth', 'tenant');

it('refuses to let back a member who is not suspended', function () {
    $w = mstatusWorld();

    mstatusCall($w, 'reactivate')->assertStatus(409)->assertJsonPath('error.code', 'member_not_suspended');

    $invited = Fx::user();
    Fx::membership($w['a'], $invited, 'INVITED');
    mstatusCall($w, 'reactivate', $invited)->assertStatus(409)->assertJsonPath('error.code', 'member_not_suspended');
    expect(Fx::db()->table('audit_logs')->where('tenant_id', $w['a'])->where('action', 'member.reactivated')->count())->toBe(0);
})->group('auth', 'tenant');

describe('a member whose employee has left', function () {
    /**
     * The member linked to an employee who has left, suspended the way an employee leaving suspends them.
     *
     * @return array{a: string, b: string, actor: string, actorToken: string, member: string, phone: string, tokens: array<string, string>, employee: string}
     */
    function mstatusLeaver(): array
    {
        $w = mstatusWorld(['member.update' => 'TENANT', 'employee.update' => 'TENANT', 'employee.view' => 'TENANT']);
        $employee = Fx::employee($w['a'], 'E-LEFT');
        Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $w['member'])->update(['employee_id' => $employee, 'status' => 'SUSPENDED', 'suspension_reason' => 'EMPLOYEE_TERMINATED']);
        Fx::db()->table('employees')->where('id', $employee)->update(['user_id' => $w['member'], 'status' => 'TERMINATED']);

        return $w + ['employee' => $employee];
    }

    it('is not let back by hand while the employee they are linked to has left, and nothing changes', function () {
        $w = mstatusLeaver();

        mstatusCall($w, 'reactivate')->assertStatus(409)->assertJsonPath('error.code', 'member_employee_terminated');

        expect(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED'])
            ->and(mstatusPhone($w, $w['a']))->toBe(403)
            ->and(Fx::db()->table('audit_logs')->where('tenant_id', $w['a'])->where('action', 'member.reactivated')->count())->toBe(0);
    })->group('auth', 'tenant', 'sec');

    it('is let back once the link has ended, and the reason of the suspension goes with it', function () {
        $w = mstatusLeaver();
        Http::send('DELETE', '/api/v1/members/'.$w['member'].'/employee', ['Authorization' => 'Bearer '.$w['actorToken'], 'X-Tenant-ID' => $w['a']])->assertNoContent();

        mstatusCall($w, 'reactivate')->assertOk();

        expect(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'ACTIVE', 'reason' => null])
            ->and(mstatusPhone($w, $w['a']))->toBe(200)
            ->and(mstatusAudit($w['a'], 'member.reactivated', 'old_values'))->toEqual(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED']);
    })->group('auth', 'tenant');

    it('is let back when the employee they are linked to was deleted', function () {
        $w = mstatusLeaver();
        Fx::db()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => now()]);

        mstatusCall($w, 'reactivate')->assertOk();

        expect(mstatusRow($w['a'], $w['member'])['status'])->toBe('ACTIVE');
    })->group('auth', 'tenant');

    it('is let back by hand when the employee has come back but the member was suspended by hand', function () {
        $w = mstatusLeaver();
        Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $w['member'])->update(['suspension_reason' => null]);
        Fx::db()->table('employees')->where('id', $w['employee'])->update(['status' => 'ACTIVE']);

        mstatusCall($w, 'reactivate')->assertOk();

        expect(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'ACTIVE', 'reason' => null]);
    })->group('auth', 'tenant');
});

it('is not let back either when the suspension was made by hand and the employee they are linked to has left since', function () {
    $w = mstatusWorld(['member.update' => 'TENANT', 'employee.update' => 'TENANT', 'employee.view' => 'TENANT']);
    $employee = Fx::employee($w['a'], 'E-HAND-LEFT');
    Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $w['member'])->update(['employee_id' => $employee]);
    Fx::db()->table('employees')->where('id', $employee)->update(['user_id' => $w['member']]);
    mstatusCall($w, 'suspend')->assertOk();
    Http::send('POST', "/api/v1/employees/{$employee}/status", ['Authorization' => 'Bearer '.$w['actorToken'], 'X-Tenant-ID' => $w['a']], ['status' => 'TERMINATED'])->assertOk();

    mstatusCall($w, 'reactivate')->assertStatus(409)->assertJsonPath('error.code', 'member_employee_terminated');

    expect(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'SUSPENDED', 'reason' => null]);
})->group('auth', 'tenant', 'sec');

it('keeps a member suspended by hand suspended when their employee leaves and comes back: only that suspension is undone by the employee', function () {
    $w = mstatusWorld(['member.update' => 'TENANT', 'employee.update' => 'TENANT', 'employee.view' => 'TENANT']);
    $employee = Fx::employee($w['a'], 'E-HAND');
    Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $w['member'])->update(['employee_id' => $employee]);
    Fx::db()->table('employees')->where('id', $employee)->update(['user_id' => $w['member']]);
    mstatusCall($w, 'suspend')->assertOk();
    $status = fn (string $to) => Http::send('POST', "/api/v1/employees/{$employee}/status", ['Authorization' => 'Bearer '.$w['actorToken'], 'X-Tenant-ID' => $w['a']], ['status' => $to])->assertOk();

    $status('TERMINATED');
    $status('ACTIVE');

    expect(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'SUSPENDED', 'reason' => null])
        ->and(mstatusPhone($w, $w['a']))->toBe(403);
})->group('auth', 'tenant', 'sec');

it('shows the reason in the member list: the employee leaving for one, nothing for one suspended by hand and for the others', function () {
    $w = mstatusWorld(['member.update' => 'TENANT', 'member.view' => 'TENANT']);
    $left = (string) ScopeFixtures::person($w['a'], null, [])->id;
    Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $left)->update(['status' => 'SUSPENDED', 'suspension_reason' => 'EMPLOYEE_TERMINATED']);
    mstatusCall($w, 'suspend')->assertOk();

    $rows = collect((array) Http::send('GET', '/api/v1/members?per_page=100', ['Authorization' => 'Bearer '.$w['actorToken'], 'X-Tenant-ID' => $w['a']])->assertOk()->json('data'));

    expect($rows->firstWhere('id', $left)['suspension_reason'])->toBe('EMPLOYEE_TERMINATED')
        ->and($rows->firstWhere('id', $w['member'])['membership_status'])->toBe('SUSPENDED')
        ->and($rows->firstWhere('id', $w['member'])['suspension_reason'])->toBeNull()
        ->and($rows->firstWhere('id', $w['actor'])['suspension_reason'])->toBeNull();
})->group('auth', 'tenant');

it('wants member.update, not member.view or anything else, and refuses a person without it, an integration token and nobody', function () {
    $w = mstatusWorld(['member.view' => 'TENANT', 'role.assign' => 'TENANT', 'employee.update' => 'TENANT']);
    $token = Fx::integrationToken($w['a'], 'ERP', $w['actor'], 'secret-erp').'|secret-erp';

    foreach (['suspend', 'reactivate'] as $action) {
        mstatusCall($w, $action)->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
        mstatusCall($w, $action, null, [], $token)->assertStatus(403);
        mstatusCall($w, $action, null, [], '')->assertStatus(401);
    }

    expect(mstatusRow($w['a'], $w['member']))->toBe(['status' => 'ACTIVE', 'reason' => null])
        ->and(mstatusToken($w['tokens']['memberA']))->toBe(200);
})->group('auth', 'tenant', 'sec');

it('answers 404, and changes nothing, for a member of another workspace and for one that does not exist', function () {
    $w = mstatusWorld();
    $other = Fx::tenant();
    $stranger = (string) ScopeFixtures::person($other, null, [])->id;

    foreach (['suspend', 'reactivate'] as $action) {
        mstatusCall($w, $action, $stranger)->assertNotFound();
        mstatusCall($w, $action, (string) Str::uuid())->assertNotFound();
        mstatusCall($w, $action, 'not-a-uuid')->assertNotFound();
    }

    expect(mstatusRow($other, $stranger))->toBe(['status' => 'ACTIVE', 'reason' => null]);
})->group('auth', 'tenant', 'sec');

it('drops the cached permission sets of the workspace when a member is suspended and when they are let back, and of no other workspace', function () {
    $w = mstatusWorld();
    $version = fn (string $tenant) => TenantRun::as($tenant, fn () => app(PermissionCacheVersion::class)->current());
    $v0 = $version($w['a']);
    $elsewhere = $version($w['b']);

    mstatusCall($w, 'suspend')->assertOk();
    $v1 = $version($w['a']);
    mstatusCall($w, 'reactivate')->assertOk();
    $v2 = $version($w['a']);

    expect($v1)->not->toBe($v0)->and($v2)->not->toBe($v1)->and($version($w['b']))->toBe($elsewhere);
    // A refusal announces nothing.
    mstatusCall($w, 'reactivate')->assertStatus(409);
    expect($version($w['a']))->toBe($v2);
})->group('auth', 'tenant');
