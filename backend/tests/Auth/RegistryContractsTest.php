<?php

use App\Shared\Contracts\DepartmentRegistry;
use App\Shared\Contracts\EmployeeMembership;
use App\Shared\Contracts\PositionRegistry;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P2-03, step 3: what HRM asks of the other modules before it gives an employee a department or a position, or
// deletes the employee. Each answer is given for the current workspace only.

it('says a department is live only while it exists, is not deleted and belongs to the workspace', function () {
    $tenant = Fx::tenant();
    $live = Fx::department($tenant, 'LIVE');
    $gone = Fx::department($tenant, 'GONE');
    Fx::db()->table('departments')->where('id', $gone)->update(['deleted_at' => now()]);
    $theirs = Fx::department(Fx::tenant(), 'THEIRS');

    $isLive = fn (string $id): bool => TenantRun::as($tenant, fn () => app(DepartmentRegistry::class)->isLiveUnderLock($id));

    expect($isLive($live))->toBeTrue()
        ->and($isLive($gone))->toBeFalse()
        ->and($isLive($theirs))->toBeFalse()
        ->and($isLive((string) Str::uuid()))->toBeFalse();
})->group('auth', 'tenant');

it('says a position is live only while it exists, is not deleted and belongs to the workspace', function () {
    $tenant = Fx::tenant();
    $live = Fx::position($tenant, 'LIVE');
    $gone = Fx::position($tenant, 'GONE');
    Fx::db()->table('positions')->where('id', $gone)->update(['deleted_at' => now()]);
    $theirs = Fx::position(Fx::tenant(), 'THEIRS');

    $isLive = fn (string $id): bool => TenantRun::as($tenant, fn () => app(PositionRegistry::class)->isLiveUnderLock($id));

    expect($isLive($live))->toBeTrue()
        ->and($isLive($gone))->toBeFalse()
        ->and($isLive($theirs))->toBeFalse()
        ->and($isLive((string) Str::uuid()))->toBeFalse();
})->group('auth', 'tenant');

it('says an employee is linked while a live membership of the workspace points at it', function () {
    $tenant = Fx::tenant();
    $linked = Fx::employee($tenant, 'E-linked');
    $free = Fx::employee($tenant, 'E-free');
    $left = Fx::employee($tenant, 'E-left');
    Fx::membership($tenant, Fx::user(), 'ACTIVE', $linked);
    Fx::membership($tenant, Fx::user(), 'ACTIVE', $left, deleted: true);

    $isLinked = fn (string $id): bool => TenantRun::as($tenant, fn () => app(EmployeeMembership::class)->isLinked($id));

    expect($isLinked($linked))->toBeTrue()
        ->and($isLinked($free))->toBeFalse()
        ->and($isLinked($left))->toBeFalse();
})->group('auth', 'tenant');

it('counts a suspended membership as linked: the pointer is still there', function () {
    $tenant = Fx::tenant();
    $employee = Fx::employee($tenant, 'E-susp');
    Fx::membership($tenant, Fx::user(), 'SUSPENDED', $employee);

    expect(TenantRun::as($tenant, fn () => app(EmployeeMembership::class)->isLinked($employee)))->toBeTrue();
})->group('auth', 'tenant');
