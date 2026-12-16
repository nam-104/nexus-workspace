<?php

use App\Modules\HRM\Application\Employees\ManageEmployees;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\MemberOffboarding;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-07, step 7.2: changing the status of an employee takes the member linked to them out of the workspace, and
// brings them back, in the same transaction. The scenario of someone who leaves, played over real HTTP with a person who
// belongs to two workspaces; then the owner, the rollback, and the order and the waiting of the locks.

/**
 * Workspace A and B. A person (the leaver) is a member of both, linked to an employee in each. A manager of A may change
 * the status of employees. The leaver made an integration token in each workspace, and somebody else made one in A.
 *
 * @return array{a: string, b: string, leaver: string, empA: string, empB: string, manager: string, phone: string, managerToken: string, tokens: array<string, string>}
 */
function offboardingScenario(): array
{
    $a = Fx::tenant();
    $b = Fx::tenant();
    $empA = Fx::employee($a, 'E-LEAVER');
    $empB = Fx::employee($b, 'E-LEAVER-B');
    $leaver = ScopeFixtures::person($a, $empA, []);
    Fx::membership($b, (string) $leaver->id, 'ACTIVE', $empB);
    $manager = ScopeFixtures::person($a, null, ['employee.update' => 'TENANT', 'employee.view' => 'TENANT']);
    $someone = (string) ScopeFixtures::person($a, null, [])->id;

    return [
        'a' => $a, 'b' => $b, 'leaver' => (string) $leaver->id, 'empA' => $empA, 'empB' => $empB,
        'manager' => (string) $manager->id, 'phone' => ScopeFixtures::token($leaver), 'managerToken' => ScopeFixtures::token($manager),
        'tokens' => [
            'leaverA' => Fx::integrationToken($a, 'Leaver A', (string) $leaver->id, 'secret-la').'|secret-la',
            'leaverB' => Fx::integrationToken($b, 'Leaver B', (string) $leaver->id, 'secret-lb').'|secret-lb',
            'someoneA' => Fx::integrationToken($a, 'Someone A', $someone, 'secret-sa').'|secret-sa',
        ],
    ];
}

/**
 * @param  array{a: string, managerToken: string}  $w
 * @return TestResponse<Response>
 */
function offboardingStatus(array $w, string $employee, string $status, ?string $reason = null): TestResponse
{
    return Http::send('POST', "/api/v1/employees/{$employee}/status", ['Authorization' => 'Bearer '.$w['managerToken'], 'X-Tenant-ID' => $w['a']], ['status' => $status] + ($reason === null ? [] : ['reason' => $reason]));
}

/**
 * The change of status made straight through the use case, inside the workspace, with no HTTP in between.
 *
 * @param  array{a: string, empA: string}  $w
 */
function offboardingDirect(array $w, string $status): Employee
{
    return TenantRun::as($w['a'], fn () => app(ManageEmployees::class)->changeStatus(Employee::query()->findOrFail($w['empA']), $status, null));
}

/**
 * What the leaver's phone gets from workspace $tenant: the status of the answer.
 *
 * @param  array{phone: string}  $w
 */
function offboardingPhone(array $w, string $tenant): int
{
    return Http::send('GET', '/api/v1/me/permissions', ['Authorization' => 'Bearer '.$w['phone'], 'X-Tenant-ID' => $tenant])->getStatusCode();
}

function offboardingToken(string $token): int
{
    return Http::send('GET', '/api/v1/ping-tenant', ['Authorization' => 'Bearer '.$token])->getStatusCode();
}

/** @return array{status: string, reason: string|null} */
function offboardingMember(string $tenant, string $user): array
{
    $row = Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user)->sole();

    return ['status' => $row->status, 'reason' => $row->suspension_reason];
}

function offboardingAudited(string $tenant, string $action): int
{
    return Fx::db()->table('audit_logs')->where('tenant_id', $tenant)->where('action', $action)->count();
}

it('plays the whole story of someone who leaves: out of this workspace at once, still in the other, and back when they return', function () {
    $w = offboardingScenario();
    expect(offboardingPhone($w, $w['a']))->toBe(200)->and(offboardingPhone($w, $w['b']))->toBe(200)
        ->and(array_map('offboardingToken', $w['tokens']))->toBe(['leaverA' => 200, 'leaverB' => 200, 'someoneA' => 200]);

    $left = offboardingStatus($w, $w['empA'], 'TERMINATED', 'Resigned')->assertOk();

    expect($left->json('data.status'))->toBe('TERMINATED')
        // Workspace A: the next request of the same phone is refused; workspace B is as it was, with the same phone.
        ->and(offboardingPhone($w, $w['a']))->toBe(403)
        ->and(Http::send('GET', '/api/v1/me/permissions', ['Authorization' => 'Bearer '.$w['phone'], 'X-Tenant-ID' => $w['a']])->json('error.code'))->toBe('not_a_member')
        ->and(offboardingPhone($w, $w['b']))->toBe(200)
        // The tokens the leaver made in A are gone; the one they made in B and the one somebody else made in A are not.
        ->and(array_map('offboardingToken', $w['tokens']))->toBe(['leaverA' => 401, 'leaverB' => 200, 'someoneA' => 200])
        ->and(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED'])
        ->and(offboardingMember($w['b'], $w['leaver']))->toBe(['status' => 'ACTIVE', 'reason' => null])
        ->and(Fx::db()->table('users')->where('id', $w['leaver'])->value('status'))->toBe('ACTIVE')
        ->and(offboardingAudited($w['a'], 'employee.status_changed'))->toBe(1)
        ->and(offboardingAudited($w['a'], 'member.suspended'))->toBe(1)
        ->and(offboardingAudited($w['a'], 'integration_token.revoked'))->toBe(1);

    offboardingStatus($w, $w['empA'], 'ACTIVE')->assertOk();

    expect(offboardingPhone($w, $w['a']))->toBe(200)
        ->and(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'ACTIVE', 'reason' => null])
        // The token that was revoked stays revoked: a new one has to be made.
        ->and(offboardingToken($w['tokens']['leaverA']))->toBe(401)
        ->and(offboardingAudited($w['a'], 'member.reinstated'))->toBe(1)
        ->and(offboardingAudited($w['a'], 'employee.status_changed'))->toBe(2);
})->group('auth', 'tenant', 'sec');

it('suspends only when the employee leaves, and brings the member back from LEAVE too', function () {
    $w = offboardingScenario();

    offboardingStatus($w, $w['empA'], 'LEAVE')->assertOk();
    expect(offboardingPhone($w, $w['a']))->toBe(200)->and(offboardingAudited($w['a'], 'member.suspended'))->toBe(0);

    offboardingStatus($w, $w['empA'], 'TERMINATED')->assertOk();
    expect(offboardingPhone($w, $w['a']))->toBe(403);

    offboardingStatus($w, $w['empA'], 'LEAVE')->assertOk();
    expect(offboardingPhone($w, $w['a']))->toBe(200)
        ->and(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'ACTIVE', 'reason' => null]);

    offboardingStatus($w, $w['empA'], 'ACTIVE')->assertOk();
    expect(offboardingPhone($w, $w['a']))->toBe(200)->and(offboardingAudited($w['a'], 'member.suspended'))->toBe(1);
})->group('auth', 'tenant');

it('does nothing, audits nothing, when the employee already has the status', function () {
    $w = offboardingScenario();
    offboardingStatus($w, $w['empA'], 'TERMINATED')->assertOk();
    $before = [Fx::db()->table('audit_logs')->count(), Fx::db()->table('personal_access_tokens')->count()];

    offboardingStatus($w, $w['empA'], 'TERMINATED')->assertOk();

    expect([Fx::db()->table('audit_logs')->count(), Fx::db()->table('personal_access_tokens')->count()])->toBe($before);
})->group('auth', 'tenant');

it('refuses the owner of the workspace with 409 and leaves the employee, the member, the tokens and the audit log as they were', function () {
    $w = offboardingScenario();
    Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $w['leaver'])->update(['is_owner' => true]);
    $before = [Fx::db()->table('audit_logs')->count(), Fx::db()->table('personal_access_tokens')->count(), offboardingMember($w['a'], $w['leaver'])];

    $refused = offboardingStatus($w, $w['empA'], 'TERMINATED', 'Resigned')->assertStatus(409);

    expect($refused->json('error.code'))->toBe('owner_cannot_be_offboarded')
        ->and(Fx::db()->table('employees')->where('id', $w['empA'])->value('status'))->toBe('ACTIVE')
        ->and([Fx::db()->table('audit_logs')->count(), Fx::db()->table('personal_access_tokens')->count(), offboardingMember($w['a'], $w['leaver'])])->toBe($before)
        ->and(offboardingAudited($w['a'], 'employee.status_changed'))->toBe(0)
        ->and(offboardingPhone($w, $w['a']))->toBe(200);

    // Once the member is unlinked the employee can leave, and the owner stays in.
    Http::send('DELETE', "/api/v1/members/{$w['leaver']}/employee", ['Authorization' => 'Bearer '.ScopeFixtures::token(ScopeFixtures::person($w['a'], null, ['member.update' => 'TENANT'])), 'X-Tenant-ID' => $w['a']])->assertNoContent();
    offboardingStatus($w, $w['empA'], 'TERMINATED')->assertOk();
    expect(offboardingPhone($w, $w['a']))->toBe(200);
})->group('auth', 'tenant', 'sec');

it('leaves the member suspended when the link is ended while the employee has left, and does not bring them back with the employee', function () {
    $w = offboardingScenario();
    offboardingStatus($w, $w['empA'], 'TERMINATED')->assertOk();

    Http::send('DELETE', "/api/v1/members/{$w['leaver']}/employee", ['Authorization' => 'Bearer '.ScopeFixtures::token(ScopeFixtures::person($w['a'], null, ['member.update' => 'TENANT'])), 'X-Tenant-ID' => $w['a']])->assertNoContent();
    offboardingStatus($w, $w['empA'], 'ACTIVE')->assertOk();

    // Nobody is linked to the employee any more, so nobody comes back; an administrator does that (P2-11).
    expect(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED'])
        ->and(offboardingPhone($w, $w['a']))->toBe(403);
})->group('auth', 'tenant');

it('does not bring back a member who was suspended for another reason, nor touch their status when the employee leaves', function () {
    $w = offboardingScenario();
    Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $w['leaver'])->update(['status' => 'SUSPENDED']);

    offboardingStatus($w, $w['empA'], 'TERMINATED')->assertOk();
    expect(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'SUSPENDED', 'reason' => null])
        // ... and the tokens they made are taken all the same
        ->and(offboardingToken($w['tokens']['leaverA']))->toBe(401);

    offboardingStatus($w, $w['empA'], 'ACTIVE')->assertOk();
    expect(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'SUSPENDED', 'reason' => null])
        ->and(offboardingAudited($w['a'], 'member.reinstated'))->toBe(0);
})->group('auth', 'tenant');

it('changes only the employee when nobody is linked to them', function () {
    $w = offboardingScenario();
    $free = Fx::employee($w['a'], 'E-FREE');

    offboardingStatus($w, $free, 'TERMINATED')->assertOk();
    offboardingStatus($w, $free, 'ACTIVE')->assertOk();

    expect(offboardingAudited($w['a'], 'member.suspended'))->toBe(0)
        ->and(offboardingAudited($w['a'], 'member.reinstated'))->toBe(0)
        ->and(offboardingToken($w['tokens']['leaverA']))->toBe(200)
        ->and(offboardingPhone($w, $w['a']))->toBe(200);
})->group('auth', 'tenant');

it('does not let a person who may not change the employee offboard anyone', function () {
    $w = offboardingScenario();
    $viewer = ScopeFixtures::token(ScopeFixtures::person($w['a'], null, ['employee.view' => 'TENANT']));

    Http::send('POST', "/api/v1/employees/{$w['empA']}/status", ['Authorization' => 'Bearer '.$viewer, 'X-Tenant-ID' => $w['a']], ['status' => 'TERMINATED'])->assertForbidden();
    // The leaver themselves, and a manager of the other workspace, cannot either.
    Http::send('POST', "/api/v1/employees/{$w['empA']}/status", ['Authorization' => 'Bearer '.$w['phone'], 'X-Tenant-ID' => $w['a']], ['status' => 'TERMINATED'])->assertForbidden();
    Http::send('POST', "/api/v1/employees/{$w['empA']}/status", ['Authorization' => 'Bearer '.$w['managerToken'], 'X-Tenant-ID' => $w['b']], ['status' => 'TERMINATED'])->assertForbidden();

    expect(Fx::db()->table('employees')->where('id', $w['empA'])->value('status'))->toBe('ACTIVE')
        ->and(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'ACTIVE', 'reason' => null]);
})->group('auth', 'tenant', 'sec');

it('rolls everything back when a step of the offboarding fails: the status, the audit log, the member and the tokens', function () {
    $w = offboardingScenario();
    $real = app(MemberOffboarding::class);
    app()->instance(MemberOffboarding::class, new class($real) implements MemberOffboarding
    {
        public function __construct(private readonly MemberOffboarding $real) {}

        public function lockMemberOf(string $employeeId): ?string
        {
            return $this->real->lockMemberOf($employeeId);
        }

        public function linkedMemberId(string $employeeId): ?string
        {
            return $this->real->linkedMemberId($employeeId);
        }

        public function suspend(string $employeeId): void
        {
            $this->real->suspend($employeeId);
            throw new RuntimeException('a step failed after the suspension');
        }

        public function reinstate(string $employeeId): void
        {
            $this->real->reinstate($employeeId);
        }
    });
    $before = [Fx::db()->table('audit_logs')->count(), Fx::db()->table('personal_access_tokens')->count()];

    expect(fn () => offboardingDirect($w, 'TERMINATED'))->toThrow(RuntimeException::class);

    expect(Fx::db()->table('employees')->where('id', $w['empA'])->value('status'))->toBe('ACTIVE')
        ->and([Fx::db()->table('audit_logs')->count(), Fx::db()->table('personal_access_tokens')->count()])->toBe($before)
        ->and(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'ACTIVE', 'reason' => null]);
})->group('auth', 'tenant', 'sec');

it('takes the member lock before the employee lock, as everywhere', function () {
    $w = offboardingScenario();
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = str_contains($query->sql, '"tenant_users"') ? 'member' : (str_contains($query->sql, '"employees"') ? 'employee' : 'other');
        }
    });

    offboardingStatus($w, $w['empA'], 'TERMINATED')->assertOk();

    // (The manager is read for the permission and the member of the employee is locked again to be suspended.)
    expect(array_slice(array_values(array_filter($locks, fn (string $lock) => $lock !== 'other')), 0, 2))->toBe(['member', 'employee']);
})->group('auth', 'tenant', 'sec');

/**
 * Runs the callback while a second connection holds a row lock, and puts everything back in a finally. With a short
 * lock_timeout, waiting is SQLSTATE 55P03.
 *
 * @param  list<mixed>  $bindings
 * @param  Closure(Closure(): void): void  $callback  gets a function that commits the holder
 */
function offboardingHeld(string $statement, array $bindings, Closure $callback): void
{
    config()->set('database.connections.offboarding_status_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('offboarding_status_holder');
    $holder->beginTransaction();
    $released = false;

    try {
        $holder->select($statement, $bindings);
        DB::statement("set lock_timeout = '300ms'");

        $callback(function () use ($holder, &$released): void {
            $holder->commit();
            $released = true;
        });
    } finally {
        DB::statement('set lock_timeout = 0');
        if (! $released && $holder->transactionLevel() > 0) {
            $holder->rollBack();
        }
        DB::purge('offboarding_status_holder');
    }
}

function offboardingWaited(Closure $callback): bool
{
    try {
        $callback();
    } catch (QueryException $e) {
        return $e->getCode() === '55P03';
    }

    return false;
}

it('waits for the member row and for the employee row, and only then changes the status', function (string $statement, string $table) {
    $w = offboardingScenario();
    $row = $table === 'tenant_users' ? Fx::db()->table('tenant_users')->where('tenant_id', $w['a'])->where('user_id', $w['leaver'])->value('id') : $w['empA'];
    $change = fn () => offboardingStatus($w, $w['empA'], 'TERMINATED');

    offboardingHeld($statement, [$row], function (Closure $release) use ($change, $w) {
        // Held, the change is refused for the lock (a 5xx here: the request could not take it in time) and nothing is written.
        expect(offboardingWaited(fn () => offboardingDirect($w, 'TERMINATED')))->toBeTrue()
            ->and(Fx::db()->table('employees')->where('id', $w['empA'])->value('status'))->toBe('ACTIVE');

        $release();
        $change()->assertOk();
    });

    expect(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED']);
})->with([
    'member row' => ['select id from tenant_users where id = ? for update', 'tenant_users'],
    'employee row' => ['select id from employees where id = ? for key share', 'employees'],
])->group('auth', 'tenant', 'sec');

it('starts again when the member linked to the employee changed while it was locking, and says 409 when it keeps changing', function () {
    $w = offboardingScenario();
    $real = app(MemberOffboarding::class);
    $make = fn (int $liesTimes) => new class($real, $liesTimes) implements MemberOffboarding
    {
        public int $looks = 0;

        public function __construct(private readonly MemberOffboarding $real, private int $lies) {}

        public function lockMemberOf(string $employeeId): ?string
        {
            $this->looks++;

            return $this->real->lockMemberOf($employeeId);
        }

        public function linkedMemberId(string $employeeId): ?string
        {
            // "Somebody linked or unlinked in between": the link read after the employee lock is not the one that was locked.
            return $this->lies-- > 0 ? 'another-member' : $this->real->linkedMemberId($employeeId);
        }

        public function suspend(string $employeeId): void
        {
            $this->real->suspend($employeeId);
        }

        public function reinstate(string $employeeId): void
        {
            $this->real->reinstate($employeeId);
        }
    };

    $twice = $make(2);
    app()->instance(MemberOffboarding::class, $twice);
    offboardingDirect($w, 'TERMINATED');
    expect($twice->looks)->toBe(3)
        ->and(offboardingMember($w['a'], $w['leaver']))->toBe(['status' => 'SUSPENDED', 'reason' => 'EMPLOYEE_TERMINATED']);

    $forever = $make(100);
    app()->instance(MemberOffboarding::class, $forever);
    $error = null;
    try {
        offboardingDirect($w, 'ACTIVE');
    } catch (BusinessException $e) {
        $error = [$e->errorCode, $e->status];
    }
    expect($error)->toBe(['employee_status_conflict', 409])
        ->and($forever->looks)->toBe(3)
        // Nothing was written by the attempts that started again.
        ->and(Fx::db()->table('employees')->where('id', $w['empA'])->value('status'))->toBe('TERMINATED')
        ->and(offboardingAudited($w['a'], 'member.reinstated'))->toBe(0);
})->group('auth', 'tenant', 'sec');
