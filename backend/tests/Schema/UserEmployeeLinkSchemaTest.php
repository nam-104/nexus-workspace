<?php

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;

// Task P2-06, step 6.1: a member and an employee record are linked one to one, tenant_users.employee_id is the source
// and employees.user_id its mirror. The database refuses a second link on either side while the rows are alive, and the
// migration brings the rows that exist into line first.

const LINK_FOREIGN_KEY = '23503';
const LINK_UNIQUE = '23505';
const LINK_MIGRATION = '2026_12_15_000001_add_user_employee_link_constraints';

/** Point employees.user_id at a user, the way the link does it (the column is not mass-assignable). */
function linkEmployeeTo(string $tenant, string $employee, ?string $user): void
{
    Fx::db()->table('employees')->where('tenant_id', $tenant)->where('id', $employee)->update(['user_id' => $user]);
}

it('refuses a second live member on the same employee, and lets it go once the first is deleted', function () {
    $tenant = Fx::tenant();
    $employee = Fx::employee($tenant);
    $first = Fx::membership($tenant, Fx::user(), 'ACTIVE', $employee);

    expect(Fx::sqlState(fn () => Fx::membership($tenant, Fx::user(), 'ACTIVE', $employee)))->toBe(LINK_UNIQUE);

    // A deleted member holds nothing: the employee can be linked again, and a deleted row can keep its pointer.
    Fx::db()->table('tenant_users')->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::membership($tenant, Fx::user(), 'ACTIVE', $employee)))->toBeNull()
        ->and(Fx::sqlState(fn () => Fx::membership($tenant, Fx::user(), 'ACTIVE', $employee, deleted: true)))->toBeNull();
})->group('db');

it('refuses a second live employee on the same user of one workspace, and lets it go once the first is deleted', function () {
    $tenant = Fx::tenant();
    $user = Fx::user();
    $first = Fx::employee($tenant, 'E-1');
    $second = Fx::employee($tenant, 'E-2');
    linkEmployeeTo($tenant, $first, $user);

    expect(Fx::sqlState(fn () => linkEmployeeTo($tenant, $second, $user)))->toBe(LINK_UNIQUE);

    Fx::db()->table('employees')->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => linkEmployeeTo($tenant, $second, $user)))->toBeNull();
})->group('db');

it('lets one user be linked to an employee in each of two workspaces', function () {
    $user = Fx::user();
    $a = Fx::tenant();
    $b = Fx::tenant();
    $employeeA = Fx::employee($a);
    $employeeB = Fx::employee($b);

    expect(Fx::sqlState(function () use ($a, $b, $user, $employeeA, $employeeB) {
        Fx::membership($a, $user, 'ACTIVE', $employeeA);
        Fx::membership($b, $user, 'ACTIVE', $employeeB);
        linkEmployeeTo($a, $employeeA, $user);
        linkEmployeeTo($b, $employeeB, $user);
    }))->toBeNull();
})->group('db');

it('refuses a member linked to an employee of another workspace', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    $foreign = Fx::employee($b);

    expect(Fx::sqlState(fn () => Fx::membership($a, Fx::user(), 'ACTIVE', $foreign)))->toBe(LINK_FOREIGN_KEY);
})->group('db');

it('keeps the mirror in step when a fixture links a member, and leaves a deleted member out of it', function () {
    $tenant = Fx::tenant();
    $user = Fx::user();
    $employee = Fx::employee($tenant, 'E-1');
    $other = Fx::employee($tenant, 'E-2');
    Fx::membership($tenant, $user, 'ACTIVE', $employee);
    Fx::membership($tenant, Fx::user(), 'ACTIVE', $other, deleted: true);

    expect(Fx::db()->table('employees')->where('id', $employee)->value('user_id'))->toBe($user)
        ->and(Fx::db()->table('employees')->where('id', $other)->value('user_id'))->toBeNull();

    Fx::releaseEmployee($tenant, $employee);
    expect(Fx::db()->table('employees')->where('id', $employee)->value('user_id'))->toBeNull()
        ->and(Fx::db()->table('tenant_users')->where('user_id', $user)->value('employee_id'))->toBeNull();
})->group('db');

it('asks an invitation, by default, not to link an employee by email', function () {
    $tenant = Fx::tenant();
    $invitation = Fx::invitation($tenant, Fx::membership($tenant, Fx::user(), 'INVITED'));

    expect(Fx::db()->table('invitations')->where('id', $invitation)->value('link_employee_by_email'))->toBeFalse();
})->group('db');

/** Run the migration of P2-06 again from before it, whatever the test did, so the next test finds the full schema. */
function migrateForward(): void
{
    expect(Artisan::call('migrate', ['--database' => 'pgsql_migrate', '--force' => true]))->toBe(0);
}

it('brings the rows of before the migration in line: a link kept one way is mirrored, a stale pointer is cleared', function () {
    expect(Fx::rollbackFrom(LINK_MIGRATION))->toBe(0);

    try {
        $tenant = Fx::tenant();
        [$kept, $stale, $deleted] = [Fx::user(), Fx::user(), Fx::user()];
        $linked = Fx::employee($tenant, 'E-1');
        $pointing = Fx::employee($tenant, 'E-2');
        $ofDeleted = Fx::employee($tenant, 'E-3');
        // Before the migration a link was kept on the member only (Fx::membership would also mirror it, so write it raw).
        Fx::db()->table('tenant_users')->insert(['tenant_id' => $tenant, 'user_id' => $kept, 'employee_id' => $linked, 'status' => 'ACTIVE']);
        Fx::db()->table('tenant_users')->insert(['tenant_id' => $tenant, 'user_id' => $deleted, 'employee_id' => $ofDeleted, 'status' => 'ACTIVE', 'deleted_at' => now()]);
        linkEmployeeTo($tenant, $pointing, $stale);
        linkEmployeeTo($tenant, $ofDeleted, $deleted);

        migrateForward();

        expect(Fx::db()->table('employees')->where('id', $linked)->value('user_id'))->toBe($kept)
            ->and(Fx::db()->table('employees')->where('id', $pointing)->value('user_id'))->toBeNull()
            ->and(Fx::db()->table('employees')->where('id', $ofDeleted)->value('user_id'))->toBeNull()
            ->and(Fx::db()->table('tenant_users')->where('user_id', $deleted)->value('employee_id'))->toBe($ofDeleted);
    } finally {
        migrateForward();
    }
})->group('db');

it('stops, naming the rows, when the old links cannot be settled without a guess', function () {
    expect(Fx::rollbackFrom(LINK_MIGRATION))->toBe(0);

    $cases = [
        'two live members linked to the same employee' => function (string $tenant, string $employee): void {
            Fx::db()->table('tenant_users')->insert(['tenant_id' => $tenant, 'user_id' => Fx::user(), 'employee_id' => $employee, 'status' => 'ACTIVE']);
            Fx::db()->table('tenant_users')->insert(['tenant_id' => $tenant, 'user_id' => Fx::user(), 'employee_id' => $employee, 'status' => 'ACTIVE']);
        },
        'a live member linked to an employee that is deleted' => function (string $tenant, string $employee): void {
            Fx::db()->table('tenant_users')->insert(['tenant_id' => $tenant, 'user_id' => Fx::user(), 'employee_id' => $employee, 'status' => 'ACTIVE']);
            Fx::db()->table('employees')->where('id', $employee)->update(['deleted_at' => now()]);
        },
        'an employee that points at a different user than the member linked to it' => function (string $tenant, string $employee): void {
            Fx::db()->table('tenant_users')->insert(['tenant_id' => $tenant, 'user_id' => Fx::user(), 'employee_id' => $employee, 'status' => 'ACTIVE']);
            linkEmployeeTo($tenant, $employee, Fx::user());
        },
    ];

    try {
        foreach ($cases as $name => $make) {
            $tenant = Fx::tenant();
            $employee = Fx::employee($tenant);
            $make($tenant, $employee);

            try {
                Artisan::call('migrate', ['--database' => 'pgsql_migrate', '--force' => true]);
                $message = null;
            } catch (Throwable $e) {
                $message = $e->getMessage();
            }

            expect($message)->toContain("{$tenant}/")->toContain('one-to-one')->toContain($name);

            // Settle it by hand, as the message asks: the data of this case goes, the next case starts clean.
            Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->delete();
            Fx::db()->table('employees')->where('tenant_id', $tenant)->delete();
        }
    } finally {
        migrateForward();
    }
})->group('db');

it('does not let mass assignment choose the user of an employee', function () {
    $employee = new Employee(['user_id' => (string) Str::uuid(), 'full_name' => 'Someone']);

    expect($employee->user_id)->toBeNull()->and($employee->full_name)->toBe('Someone');
});

it('does not let mass assignment choose the employee of a member', function () {
    $member = new TenantUser(['user_id' => (string) Str::uuid(), 'employee_id' => (string) Str::uuid()]);

    expect($member->employee_id)->toBeNull();
});
