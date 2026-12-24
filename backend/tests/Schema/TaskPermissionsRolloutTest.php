<?php

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-03: a tenant made before the task permissions existed receives them when the migrations run (the sync of
// the permission catalog grants a new permission, with its default scope, to the built-in Admin and Member of every
// tenant), and leaves what the tenant configured alone.

const TASK_CODES = ['task.create', 'task.view', 'task.update', 'task.delete'];

/**
 * The scope each role of the tenant holds for the task permissions, per role code.
 *
 * @return array<string, array<string, string>>
 */
function taskGrantsByRole(string $tenant): array
{
    $rows = Fx::db()->table('role_permissions as rp')
        ->join('roles as r', 'r.id', '=', 'rp.role_id')
        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->where('rp.tenant_id', $tenant)
        ->whereIn('p.action', TASK_CODES)
        ->orderBy('p.action')
        ->get(['r.code as role', 'p.action as action', 'rp.data_scope as scope']);

    $byRole = [];
    foreach ($rows as $row) {
        $byRole[(string) $row->role][(string) $row->action] = (string) $row->scope;
    }
    ksort($byRole);

    return $byRole;
}

/** A tenant as it was before P3-03: its roles hold nothing about tasks, and the catalog has no such rows. */
function tenantBeforeTasks(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    Fx::role($tenant, 'task_custom');
    Fx::db()->table('role_permissions')->whereIn('permission_id', Fx::db()->table('permissions')->whereIn('action', TASK_CODES)->pluck('id'))->delete();
    Fx::db()->table('permissions')->whereIn('action', TASK_CODES)->delete();

    return $tenant;
}

it('gives the task permissions to the Admin and Member that exist already, at their default scope, and to no other role', function () {
    $tenant = tenantBeforeTasks();
    expect(taskGrantsByRole($tenant))->toBe([]);

    $result = app(SyncPermissions::class)(PermissionCatalog::all());

    expect($result->created)->toEqualCanonicalizing(TASK_CODES)
        ->and(taskGrantsByRole($tenant))->toBe([
            'admin' => [
                'task.create' => 'TENANT', 'task.delete' => 'TENANT', 'task.update' => 'TENANT', 'task.view' => 'TENANT',
            ],
            'member' => [
                'task.create' => 'PARTICIPANT', 'task.delete' => 'PARTICIPANT', 'task.update' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT',
            ],
        ]);
})->group('db', 'rbac', 'tenant');

it('does not give a task permission back to a tenant that took it away', function () {
    $tenant = tenantBeforeTasks();
    app(SyncPermissions::class)(PermissionCatalog::all());
    // The tenant takes task.create away from its Member; a later sync finds nothing new and must not put it back.
    Fx::db()->table('role_permissions')
        ->where('tenant_id', $tenant)
        ->where('role_id', Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'member')->value('id'))
        ->where('permission_id', Fx::db()->table('permissions')->where('action', 'task.create')->value('id'))
        ->delete();

    $again = app(SyncPermissions::class)(PermissionCatalog::all());

    expect($again->changedNothing())->toBeTrue()
        ->and(array_keys(taskGrantsByRole($tenant)['member']))->not->toContain('task.create');
})->group('db', 'rbac', 'tenant');
