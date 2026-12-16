<?php

use App\Modules\HRM\Application\Employees\ManageEmployees;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Tenant\Application\Members\ManageMemberEmployeeLink;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-06, step 6.2: linking a member to an employee and ending the link, written on both sides in one transaction.
// The branches of the rules, the removal of a member, a random series of operations that must never break the one-to-one
// mirror, and the order of the locks (member first, employee second).

/**
 * A workspace of the scope fixtures and a person who may link: employee.view over the scope given.
 *
 * @return array{tenant: string, emp: array<string, string>, actor: User, request: Request}
 */
function linkWorld(string $scope = 'TENANT', ?string $actorEmployee = null): array
{
    $world = ScopeFixtures::world();
    $actor = ScopeFixtures::person($world['tenant'], $actorEmployee === null ? null : $world['emp'][$actorEmployee], ['employee.view' => $scope]);

    return ['tenant' => $world['tenant'], 'emp' => $world['emp'], 'actor' => $actor, 'request' => linkRequestOf($actor)];
}

function linkRequestOf(User $actor): Request
{
    $request = Request::create('/x');
    $request->setUserResolver(fn () => $actor);

    return $request;
}

/** A member of the workspace (a person who is in no data of the fixtures yet), as the model the use case takes. */
function linkMember(string $tenant, string $status = 'ACTIVE'): TenantUser
{
    $id = Fx::membership($tenant, Fx::user(), $status);

    return TenantRun::as($tenant, fn () => TenantUser::query()->findOrFail($id));
}

/** @param  array{tenant: string, request: Request}  $world */
function linkTo(array $world, TenantUser $member, string $employeeId, ?Request $request = null): TenantUser
{
    return TenantRun::as($world['tenant'], fn () => app(ManageMemberEmployeeLink::class)->link($request ?? $world['request'], $member, $employeeId));
}

function unlinkOf(string $tenant, TenantUser $member): TenantUser
{
    return TenantRun::as($tenant, fn () => app(ManageMemberEmployeeLink::class)->unlink($member));
}

/** The error code a callback ends with, or null when it succeeds. */
function linkError(Closure $callback): ?string
{
    try {
        $callback();
    } catch (BusinessException $e) {
        return $e->errorCode;
    }

    return null;
}

/**
 * The workspace's live links read from the member side and from the employee side: the two must be the same set.
 *
 * @return array{0: array<int, string>, 1: array<int, string>}
 */
function linkSides(string $tenant): array
{
    $db = Fx::db();
    $members = $db->table('tenant_users')->where('tenant_id', $tenant)->whereNull('deleted_at')->whereNotNull('employee_id')
        ->get(['user_id', 'employee_id'])->map(fn ($r) => "{$r->user_id}|{$r->employee_id}")->sort()->values()->all();
    $employees = $db->table('employees')->where('tenant_id', $tenant)->whereNull('deleted_at')->whereNotNull('user_id')
        ->get(['user_id', 'id'])->map(fn ($r) => "{$r->user_id}|{$r->id}")->sort()->values()->all();

    return [$members, $employees];
}

it('links a member to an employee on both sides and records it', function () {
    $world = linkWorld();
    $member = linkMember($world['tenant']);
    $employee = $world['emp']['E-sales1'];

    $linked = linkTo($world, $member, $employee);

    expect($linked->employee_id)->toBe($employee)
        ->and(Fx::db()->table('tenant_users')->where('id', $member->id)->value('employee_id'))->toBe($employee)
        ->and(Fx::db()->table('employees')->where('id', $employee)->value('user_id'))->toBe($member->user_id);

    $audit = fn () => Fx::db()->table('audit_logs')->where('tenant_id', $world['tenant'])->where('action', 'member.employee_linked');
    expect($audit()->value('resource_id'))->toBe($member->id)
        ->and(json_decode((string) $audit()->value('new_values'), true))->toBe(['user_id' => $member->user_id, 'employee_id' => $employee]);
})->group('auth', 'tenant');

it('ends the link on both sides, in every status of the member and of the employee, and records it', function (string $status, string $employeeStatus) {
    $world = linkWorld();
    $member = linkMember($world['tenant']);
    $employee = $world['emp']['E-sales1'];
    linkTo($world, $member, $employee);
    Fx::db()->table('tenant_users')->where('id', $member->id)->update(['status' => $status]);
    Fx::db()->table('employees')->where('id', $employee)->update(['status' => $employeeStatus]);

    $ended = unlinkOf($world['tenant'], $member);

    expect($ended->employee_id)->toBeNull()
        ->and(Fx::db()->table('tenant_users')->where('id', $member->id)->value('employee_id'))->toBeNull()
        ->and(Fx::db()->table('employees')->where('id', $employee)->value('user_id'))->toBeNull()
        ->and(Fx::db()->table('users')->where('id', $member->user_id)->exists())->toBeTrue()
        ->and(Fx::db()->table('employees')->where('id', $employee)->whereNull('deleted_at')->exists())->toBeTrue()
        ->and(Fx::db()->table('audit_logs')->where('tenant_id', $world['tenant'])->where('action', 'member.employee_unlinked')->exists())->toBeTrue();
})->with([
    'active member, active employee' => ['ACTIVE', 'ACTIVE'],
    'suspended member' => ['SUSPENDED', 'ACTIVE'],
    'employee who has left' => ['ACTIVE', 'TERMINATED'],
    'employee on leave' => ['ACTIVE', 'LEAVE'],
])->group('auth', 'tenant');

it('refuses, with its own code, each link that cannot be made', function () {
    $world = linkWorld();
    $employee = $world['emp']['E-sales1'];
    $tenant = $world['tenant'];

    $invited = linkMember($tenant, 'INVITED');
    expect(linkError(fn () => linkTo($world, $invited, $employee)))->toBe('member_not_active');

    $linked = linkMember($tenant);
    linkTo($world, $linked, $employee);
    expect(linkError(fn () => linkTo($world, $linked, $world['emp']['E-sales2'])))->toBe('member_already_linked')
        ->and(linkError(fn () => linkTo($world, $linked, $employee)))->toBe('member_already_linked');

    expect(linkError(fn () => linkTo($world, linkMember($tenant), $employee)))->toBe('employee_already_linked');

    $left = $world['emp']['E-north'];
    Fx::db()->table('employees')->where('id', $left)->update(['status' => 'TERMINATED']);
    expect(linkError(fn () => linkTo($world, linkMember($tenant), $left)))->toBe('employee_terminated');

    $deleted = $world['emp']['E-field'];
    Fx::db()->table('employees')->where('id', $deleted)->update(['deleted_at' => now()]);
    expect(linkError(fn () => linkTo($world, linkMember($tenant), $deleted)))->toBe('employee_not_found')
        ->and(linkError(fn () => linkTo($world, linkMember($tenant), (string) Str::uuid())))->toBe('employee_not_found');

    $mine = linkMember($tenant);
    expect(linkError(fn () => unlinkOf($tenant, $mine)))->toBe('member_not_linked');
})->group('auth', 'tenant');

it('does not link to an employee of another workspace, and answers as for one that does not exist', function () {
    $world = linkWorld();
    $foreign = Fx::employee(Fx::tenant(), 'E-x');

    expect(linkError(fn () => linkTo($world, linkMember($world['tenant']), $foreign)))->toBe('employee_not_found');
})->group('auth', 'tenant', 'sec');

it('answers an employee outside the scope of whoever links like one that does not exist, and refuses someone with no employee.view', function () {
    $world = linkWorld('DEPARTMENT', 'E-sales1');
    $member = linkMember($world['tenant']);

    // Inside the department of the actor: allowed. Outside it, and a made-up id: the same answer.
    expect(linkError(fn () => linkTo($world, $member, $world['emp']['E-sales2'])))->toBeNull();
    $other = linkMember($world['tenant']);
    expect(linkError(fn () => linkTo($world, $other, $world['emp']['E-hq'])))->toBe('employee_not_found')
        ->and(linkError(fn () => linkTo($world, $other, (string) Str::uuid())))->toBe('employee_not_found');

    $nobody = ScopeFixtures::person($world['tenant'], null, []);
    expect(fn () => linkTo($world, $other, $world['emp']['E-sales2'], linkRequestOf($nobody)))->toThrow(AuthorizationException::class);
})->group('auth', 'tenant', 'sec');

it('lets go of the employee when the member is removed, and the employee can be linked again', function () {
    $world = linkWorld();
    $employee = $world['emp']['E-sales1'];
    $member = linkMember($world['tenant']);
    linkTo($world, $member, $employee);

    TenantRun::as($world['tenant'], fn () => DB::transaction(fn () => TenantUser::query()->findOrFail($member->id)->delete()));

    expect(Fx::db()->table('employees')->where('id', $employee)->value('user_id'))->toBeNull()
        // the removed member keeps the pointer as a trace
        ->and(Fx::db()->table('tenant_users')->where('id', $member->id)->value('employee_id'))->toBe($employee)
        ->and(linkError(fn () => linkTo($world, linkMember($world['tenant']), $employee)))->toBeNull();
})->group('auth', 'tenant');

it('brings a removed member back unlinked, whatever happened to the employee they had', function () {
    $world = linkWorld();
    $tenant = $world['tenant'];
    $restore = fn (string $id) => TenantRun::as($tenant, fn () => DB::transaction(fn () => TenantUser::withTrashed()->findOrFail($id)->restore()));
    $remove = fn (string $id) => TenantRun::as($tenant, fn () => DB::transaction(fn () => TenantUser::query()->findOrFail($id)->delete()));

    // The employee is free again when the member returns: the member is unlinked, the employee is left alone.
    $member = linkMember($tenant);
    linkTo($world, $member, $world['emp']['E-sales1']);
    $remove($member->id);
    $restore($member->id);
    expect(Fx::db()->table('tenant_users')->where('id', $member->id)->value('employee_id'))->toBeNull()
        ->and(Fx::db()->table('employees')->where('id', $world['emp']['E-sales1'])->value('user_id'))->toBeNull();

    // The employee was linked to someone else meanwhile: coming back raises no conflict and takes nothing from them.
    $first = linkMember($tenant);
    linkTo($world, $first, $world['emp']['E-sales2']);
    $remove($first->id);
    $second = linkMember($tenant);
    linkTo($world, $second, $world['emp']['E-sales2']);
    $restore($first->id);
    expect(Fx::db()->table('employees')->where('id', $world['emp']['E-sales2'])->value('user_id'))->toBe($second->user_id)
        ->and(Fx::db()->table('tenant_users')->where('id', $first->id)->value('employee_id'))->toBeNull();

    // restore() on a member who was never removed changes nothing: the link stays, on both sides.
    $restore($second->id);
    expect(Fx::db()->table('tenant_users')->where('id', $second->id)->value('employee_id'))->toBe($world['emp']['E-sales2'])
        ->and(linkSides($tenant)[0])->toBe(linkSides($tenant)[1]);
})->group('auth', 'tenant');

it('keeps the two sides the same set through a random series of operations', function () {
    mt_srand(20261215);
    $world = linkWorld();
    $tenant = $world['tenant'];
    $pool = array_values(array_filter($world['emp'], fn (string $id, string $code) => $code !== 'E-loose', ARRAY_FILTER_USE_BOTH));
    $people = [linkMember($tenant), linkMember($tenant), linkMember($tenant), linkMember($tenant)];
    $ops = ['link', 'link', 'link', 'link', 'unlink', 'unlink', 'unlink', 'remove-member', 'restore-member', 'restore-member', 'rejoin', 'rejoin', 'delete-employee', 'terminate', 'reinstate', 'reinstate', 'hire'];
    $done = array_fill_keys(array_unique($ops), 0) + ['refused' => 0];

    for ($step = 1; $step <= 240; $step++) {
        $who = mt_rand(0, count($people) - 1);
        $employee = $pool[mt_rand(0, count($pool) - 1)];
        $op = $ops[mt_rand(0, count($ops) - 1)];

        $run = match ($op) {
            'link' => fn () => linkTo($world, $people[$who], $employee),
            'unlink' => fn () => unlinkOf($tenant, $people[$who]),
            'delete-employee' => fn () => TenantRun::as($tenant, fn () => app(ManageEmployees::class)->delete(Employee::query()->findOrFail($employee))),
            'remove-member' => fn () => TenantRun::as($tenant, fn () => DB::transaction(fn () => TenantUser::query()->findOrFail($people[$who]->id)->delete())),
            'restore-member' => fn () => TenantRun::as($tenant, fn () => DB::transaction(fn () => TenantUser::withTrashed()->findOrFail($people[$who]->id)->restore())),
            'rejoin' => function () use (&$people, $who, $tenant) {
                // A removed member comes back as a new membership of the same account (refused while the old one is alive).
                $people[$who] = TenantRun::as($tenant, fn () => TenantUser::query()->findOrFail(Fx::membership($tenant, $people[$who]->user_id)));
            },
            'terminate' => fn () => Fx::db()->table('employees')->where('id', $employee)->update(['status' => 'TERMINATED']),
            'reinstate' => fn () => Fx::db()->table('employees')->where('id', $employee)->update(['status' => 'ACTIVE']),
            'hire' => function () use (&$pool, $tenant, $step) {
                $pool[] = Fx::employee($tenant, "E-new{$step}");
            },
        };

        try {
            $run();
            $done[$op]++;
        } catch (BusinessException|ModelNotFoundException|QueryException $e) {
            // A refused operation is an answer; only a database error that is not a unique/foreign key one is a bug.
            if ($e instanceof QueryException && ! in_array($e->getCode(), ['23505', '23503'], true)) {
                throw $e;
            }
            $done['refused']++;
        }

        [$members, $employees] = linkSides($tenant);
        expect($employees)->toBe($members, "step {$step} ({$op})");
    }

    // The series is not a quiet one: links, unlinks, removals and deletes all went through, and many things were refused.
    expect($done['link'])->toBeGreaterThan(10)->and($done['unlink'])->toBeGreaterThan(5)->and($done['remove-member'])->toBeGreaterThan(2)->and($done['restore-member'])->toBeGreaterThan(2)
        ->and($done['delete-employee'])->toBeGreaterThan(1)->and($done['refused'])->toBeGreaterThan(10);
})->group('auth', 'tenant');

// Real races cannot be repeated, so one side is held on a second connection and the code under test is expected to wait
// for it; with a short lock_timeout, waiting is SQLSTATE 55P03. The employee row is held with FOR KEY SHARE: it blocks
// only a SELECT ... FOR UPDATE, not the plain UPDATE that comes after, so the test shows that the code takes the row lock
// itself and does not just wait for its own write.

/**
 * Runs the callback while a second connection holds a row lock, and puts everything back in a finally.
 *
 * @param  list<mixed>  $bindings
 * @param  Closure(Closure(): void, ConnectionInterface): void  $callback  gets a function that commits the holder, and the holder
 */
function linkHeldRow(string $statement, array $bindings, Closure $callback): void
{
    config()->set('database.connections.link_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('link_holder');
    $holder->beginTransaction();
    $released = false;

    try {
        $holder->select($statement, $bindings);
        DB::statement("set lock_timeout = '300ms'");

        $callback(function () use ($holder, &$released): void {
            $holder->commit();
            $released = true;
        }, $holder);
    } finally {
        DB::statement('set lock_timeout = 0');
        if (! $released && $holder->transactionLevel() > 0) {
            $holder->rollBack();
        }
        DB::purge('link_holder');
    }
}

function linkWaited(Closure $callback): bool
{
    try {
        $callback();
    } catch (QueryException $e) {
        return $e->getCode() === '55P03';
    }

    return false;
}

it('waits for the employee row when it links, and finds the employee gone once a delete has committed', function () {
    $world = linkWorld();
    $employee = $world['emp']['E-sales1'];
    $member = linkMember($world['tenant']);

    linkHeldRow('select id from employees where id = ? for key share', [$employee], function (Closure $release, ConnectionInterface $holder) use ($world, $member, $employee) {
        expect(linkWaited(fn () => linkTo($world, $member, $employee)))->toBeTrue();

        // The other request deletes the employee and commits; the link that was waiting is refused, not written.
        $holder->table('employees')->where('id', $employee)->update(['deleted_at' => now()]);
        $release();

        expect(linkError(fn () => linkTo($world, $member, $employee)))->toBe('employee_not_found')
            ->and(Fx::db()->table('tenant_users')->where('id', $member->id)->value('employee_id'))->toBeNull();
    });
})->group('auth', 'tenant', 'sec');

it('waits for the employee row when it deletes, and is refused once a link has committed', function () {
    $world = linkWorld();
    $employee = $world['emp']['E-sales1'];
    $member = linkMember($world['tenant']);
    $delete = fn () => TenantRun::as($world['tenant'], fn () => app(ManageEmployees::class)->delete(Employee::query()->findOrFail($employee)));

    linkHeldRow('select id from employees where id = ? for key share', [$employee], function (Closure $release, ConnectionInterface $holder) use ($member, $employee, $delete) {
        expect(linkWaited($delete))->toBeTrue();

        // The other request links the member and commits; the delete that was waiting sees the link and refuses.
        $holder->table('tenant_users')->where('id', $member->id)->update(['employee_id' => $employee]);
        $holder->table('employees')->where('id', $employee)->update(['user_id' => $member->user_id]);
        $release();

        expect(linkError($delete))->toBe('employee_linked_to_member')
            ->and(Fx::db()->table('employees')->where('id', $employee)->whereNull('deleted_at')->exists())->toBeTrue();
    });
})->group('auth', 'tenant', 'sec');

it('waits for the member row, so two links of one member cannot both pass the check', function () {
    $world = linkWorld();
    $member = linkMember($world['tenant']);

    linkHeldRow('select id from tenant_users where id = ? for update', [$member->id], function (Closure $release, ConnectionInterface $holder) use ($world, $member) {
        expect(linkWaited(fn () => linkTo($world, $member, $world['emp']['E-sales1'])))->toBeTrue()
            ->and(linkWaited(fn () => unlinkOf($world['tenant'], $member)))->toBeTrue();

        // The other request linked this member first; ours is refused rather than overwriting.
        $holder->table('tenant_users')->where('id', $member->id)->update(['employee_id' => $world['emp']['E-sales2']]);
        $holder->table('employees')->where('id', $world['emp']['E-sales2'])->update(['user_id' => $member->user_id]);
        $release();

        expect(linkError(fn () => linkTo($world, $member, $world['emp']['E-sales1'])))->toBe('member_already_linked');
    });
})->group('auth', 'tenant', 'sec');

it('does not wait for the lock of an employee of another workspace', function () {
    $world = linkWorld();
    $member = linkMember($world['tenant']);
    $foreign = Fx::employee(Fx::tenant(), 'E-y');

    linkHeldRow('select id from employees where id = ? for update', [$foreign], function () use ($world, $member) {
        expect(linkWaited(fn () => linkTo($world, $member, $world['emp']['E-sales1'])))->toBeFalse();
    });
})->group('auth', 'tenant', 'sec');
