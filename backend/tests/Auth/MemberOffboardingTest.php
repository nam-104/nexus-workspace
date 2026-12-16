<?php

use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use App\Shared\Contracts\MemberOffboarding;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P2-07, step 7.1: what the offboarding does to the member linked to an employee and to the integration tokens they
// made, and what undoes it, called through the contract HRM will call. The status change itself is step 7.2.

const OFFBOARDING_CHECK = '23514';

/**
 * A workspace with an active member linked to an employee, and an integration token that member made.
 *
 * @return array{tenant: string, employee: string, user: string, member: string, token: string}
 */
function offboardingWorld(string $status = 'ACTIVE', bool $owner = false): array
{
    $tenant = Fx::tenant();
    $employee = Fx::employee($tenant, 'E-1');
    $user = Fx::user();
    $member = Fx::membership($tenant, $user, $status, $employee);
    Fx::db()->table('tenant_users')->where('id', $member)->update(['is_owner' => $owner]);

    return ['tenant' => $tenant, 'employee' => $employee, 'user' => $user, 'member' => $member, 'token' => Fx::integrationToken($tenant, 'ERP', $user, 'secret-1')];
}

function offboard(string $tenant, string $employee): void
{
    TenantRun::as($tenant, fn () => DB::transaction(fn () => app(MemberOffboarding::class)->suspend($employee)));
}

function reinstateOf(string $tenant, string $employee): void
{
    TenantRun::as($tenant, fn () => DB::transaction(fn () => app(MemberOffboarding::class)->reinstate($employee)));
}

/** @return array{status: string, reason: string|null} */
function offboardingState(string $member): array
{
    $row = Fx::db()->table('tenant_users')->where('id', $member)->sole();

    return ['status' => $row->status, 'reason' => $row->suspension_reason];
}

it('suspends the active member linked to the employee, says why, and audits it', function () {
    $w = offboardingWorld();

    offboard($w['tenant'], $w['employee']);

    $audit = fn (string $column) => json_decode((string) Fx::db()->table('audit_logs')->where('tenant_id', $w['tenant'])->where('action', 'member.suspended')->value($column), true);
    expect(offboardingState($w['member']))->toBe(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED'])
        ->and(Fx::db()->table('audit_logs')->where('action', 'member.suspended')->value('resource_id'))->toBe($w['member'])
        ->and($audit('old_values'))->toBe(['status' => 'ACTIVE'])
        ->and($audit('new_values'))->toEqual(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED', 'employee_id' => $w['employee'], 'revoked_count' => 1])
        // The link stays: the member still points at the employee, who is the one to come back.
        ->and(Fx::db()->table('tenant_users')->where('id', $w['member'])->value('employee_id'))->toBe($w['employee'])
        ->and(Fx::db()->table('users')->where('id', $w['user'])->exists())->toBeTrue();
})->group('auth', 'tenant');

it('revokes the integration tokens the member made, and no one else\'s, and none in another workspace', function () {
    $w = offboardingWorld();
    $someoneElse = Fx::integrationToken($w['tenant'], 'Other', Fx::user(), 'secret-2');
    $noCreator = Fx::integrationToken($w['tenant'], 'Nobody', null, 'secret-3');
    $second = Fx::integrationToken($w['tenant'], 'Second', $w['user'], 'secret-4');
    $elsewhere = Fx::integrationToken($other = Fx::tenant(), 'Elsewhere', $w['user'], 'secret-5');
    Fx::membership($other, $w['user'], 'ACTIVE');
    Fx::db()->table('personal_access_tokens')->insert(['tokenable_type' => 'user', 'tokenable_id' => $w['user'], 'name' => 'phone', 'token' => hash('sha256', 'device'), 'abilities' => '["*"]']);

    offboard($w['tenant'], $w['employee']);

    $left = Fx::db()->table('personal_access_tokens')->pluck('id')->all();
    expect(array_intersect($left, [$w['token'], $second]))->toBe([])
        ->and($left)->toContain($someoneElse)->toContain($noCreator)->toContain($elsewhere)
        // the member's own phone is not an integration token and is not touched
        ->and(Fx::db()->table('personal_access_tokens')->where('name', 'phone')->exists())->toBeTrue()
        ->and(Fx::db()->table('tenant_users')->where('tenant_id', $other)->where('user_id', $w['user'])->value('status'))->toBe('ACTIVE');

    $revoked = Fx::db()->table('audit_logs')->where('tenant_id', $w['tenant'])->where('action', 'integration_token.revoked')->get();
    expect($revoked)->toHaveCount(2)
        ->and($revoked->pluck('resource_id')->sort()->values()->all())->toBe(collect([$w['token'], $second])->sort()->values()->all())
        ->and(json_decode((string) Fx::db()->table('audit_logs')->where('tenant_id', $w['tenant'])->where('action', 'integration_token.revoked')->value('new_values'), true))->toBe(['reason' => 'creator_left']);
})->group('auth', 'tenant', 'sec');

it('refuses to offboard the owner of the workspace, with 409, and changes nothing', function () {
    $w = offboardingWorld(owner: true);
    $before = [offboardingState($w['member']), Fx::db()->table('personal_access_tokens')->count(), Fx::db()->table('audit_logs')->count()];

    $error = null;
    try {
        offboard($w['tenant'], $w['employee']);
    } catch (BusinessException $e) {
        $error = [$e->errorCode, $e->status];
    }
    expect($error)->toBe(['owner_cannot_be_offboarded', 409]);

    expect([offboardingState($w['member']), Fx::db()->table('personal_access_tokens')->count(), Fx::db()->table('audit_logs')->count()])->toBe($before);
})->group('auth', 'tenant');

it('does nothing for an employee nobody is linked to, and for a member who was removed', function () {
    $w = offboardingWorld();
    $free = Fx::employee($w['tenant'], 'E-free');
    $removed = Fx::employee($w['tenant'], 'E-gone');
    Fx::membership($w['tenant'], Fx::user(), 'ACTIVE', $removed, deleted: true);
    $before = [Fx::db()->table('personal_access_tokens')->count(), Fx::db()->table('audit_logs')->count()];

    offboard($w['tenant'], $free);
    offboard($w['tenant'], $removed);

    expect([Fx::db()->table('personal_access_tokens')->count(), Fx::db()->table('audit_logs')->count()])->toBe($before)
        ->and(offboardingState($w['member']))->toBe(['status' => 'ACTIVE', 'reason' => null]);
})->group('auth', 'tenant');

it('keeps the status and the reason of a member who was suspended already, and still takes the tokens they made', function () {
    $w = offboardingWorld('SUSPENDED');

    offboard($w['tenant'], $w['employee']);

    expect(offboardingState($w['member']))->toBe(['status' => 'SUSPENDED', 'reason' => null])
        ->and(Fx::db()->table('personal_access_tokens')->where('id', $w['token'])->exists())->toBeFalse()
        ->and(Fx::db()->table('audit_logs')->where('action', 'member.suspended')->exists())->toBeFalse();
})->group('auth', 'tenant');

it('reinstates the member who was suspended because the employee left, and not the tokens', function () {
    $w = offboardingWorld();
    offboard($w['tenant'], $w['employee']);

    reinstateOf($w['tenant'], $w['employee']);

    $audit = fn (string $column) => json_decode((string) Fx::db()->table('audit_logs')->where('action', 'member.reinstated')->value($column), true);
    expect(offboardingState($w['member']))->toBe(['status' => 'ACTIVE', 'reason' => null])
        ->and($audit('old_values'))->toEqual(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED'])
        ->and($audit('new_values'))->toEqual(['status' => 'ACTIVE', 'employee_id' => $w['employee']])
        ->and(Fx::db()->table('personal_access_tokens')->where('id', $w['token'])->exists())->toBeFalse();
})->group('auth', 'tenant');

it('leaves a member who was suspended for another reason, and an active member, as they are when the employee comes back', function (string $status) {
    $w = offboardingWorld($status);

    reinstateOf($w['tenant'], $w['employee']);

    expect(offboardingState($w['member']))->toBe(['status' => $status, 'reason' => null])
        ->and(Fx::db()->table('audit_logs')->where('action', 'member.reinstated')->exists())->toBeFalse();
})->with(['suspended by someone else' => ['SUSPENDED'], 'active' => ['ACTIVE']])->group('auth', 'tenant');

it('drops the cached permission sets of the workspace when a member is suspended or comes back, after the commit', function () {
    $w = offboardingWorld();
    $version = fn () => TenantRun::as($w['tenant'], fn () => app(PermissionCacheVersion::class)->current());
    $v0 = $version();

    // Inside a transaction that is rolled back, nothing is announced.
    try {
        TenantRun::as($w['tenant'], fn () => DB::transaction(function () use ($w) {
            app(MemberOffboarding::class)->suspend($w['employee']);
            throw new RuntimeException('rolled back');
        }));
    } catch (RuntimeException) {
    }
    expect($version())->toBe($v0);

    offboard($w['tenant'], $w['employee']);
    $v1 = $version();
    reinstateOf($w['tenant'], $w['employee']);
    $v2 = $version();

    expect($v1)->not->toBe($v0)->and($v2)->not->toBe($v1)
        // Another workspace keeps its sets.
        ->and(TenantRun::as(Fx::tenant(), fn () => app(PermissionCacheVersion::class)->current()))->not->toBe($v1);
})->group('auth', 'tenant');

it('locks the member row when it looks for the member, and does not when it only reads', function () {
    $w = offboardingWorld();
    config()->set('database.connections.offboarding_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('offboarding_holder');
    $holder->beginTransaction();

    try {
        $holder->select('select id from tenant_users where id = ? for update', [$w['member']]);
        DB::statement("set lock_timeout = '300ms'");

        $waited = function (Closure $call): bool {
            try {
                $call();
            } catch (QueryException $e) {
                return $e->getCode() === '55P03';
            }

            return false;
        };
        $offboarding = fn () => app(MemberOffboarding::class);

        expect($waited(fn () => TenantRun::as($w['tenant'], fn () => DB::transaction(fn () => $offboarding()->lockMemberOf($w['employee'])))))->toBeTrue()
            ->and(TenantRun::as($w['tenant'], fn () => $offboarding()->linkedMemberId($w['employee'])))->toBe($w['member'])
            ->and(TenantRun::as($w['tenant'], fn () => $offboarding()->linkedMemberId(Fx::employee($w['tenant'], 'E-other'))))->toBeNull();
    } finally {
        DB::statement('set lock_timeout = 0');
        $holder->rollBack();
        DB::purge('offboarding_holder');
    }

    expect(TenantRun::as($w['tenant'], fn () => DB::transaction(fn () => app(MemberOffboarding::class)->lockMemberOf($w['employee']))))->toBe($w['member']);
})->group('auth', 'tenant', 'sec');

it('refuses a reason on a member who is not suspended, and a reason that is not one of ours', function () {
    $w = offboardingWorld();
    $set = fn (string $status, ?string $reason) => Fx::sqlState(fn () => Fx::db()->table('tenant_users')->where('id', $w['member'])->update(['status' => $status, 'suspension_reason' => $reason]));

    expect($set('ACTIVE', 'EMPLOYEE_TERMINATED'))->toBe(OFFBOARDING_CHECK)
        ->and($set('SUSPENDED', 'SOMETHING_ELSE'))->toBe(OFFBOARDING_CHECK)
        ->and($set('SUSPENDED', 'EMPLOYEE_TERMINATED'))->toBeNull()
        ->and($set('SUSPENDED', null))->toBeNull()
        ->and($set('ACTIVE', null))->toBeNull();
})->group('db');
