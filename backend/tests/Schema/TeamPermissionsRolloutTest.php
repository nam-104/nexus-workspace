<?php

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Organization\Application\Teams\ManageTeams;
use App\Shared\Exceptions\BusinessException;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P2-04: a workspace that was made before the team permissions existed receives them when the migrations run (the
// sync of the permission catalog grants a new permission, with its default scope, to the built-in Admin and Member of
// every workspace), and leaves what the workspace configured alone.

const TEAM_CODES = ['team.view', 'team.create', 'team.update', 'team.delete', 'team.manage_members'];

/**
 * The scope each role of the workspace holds for the team permissions, per role code.
 *
 * @return array<string, array<string, string>>
 */
function teamGrantsByRole(string $tenant): array
{
    $rows = Fx::db()->table('role_permissions as rp')
        ->join('roles as r', 'r.id', '=', 'rp.role_id')
        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->where('rp.tenant_id', $tenant)
        ->whereIn('p.action', TEAM_CODES)
        ->orderBy('p.action')
        ->get(['r.code as role', 'p.action as action', 'rp.data_scope as scope']);

    $byRole = [];
    foreach ($rows as $row) {
        $byRole[(string) $row->role][(string) $row->action] = (string) $row->scope;
    }
    ksort($byRole);

    return $byRole;
}

/** A workspace as it was before the team permissions: its roles hold nothing about teams, and the table has no such rows. */
function workspaceBeforeTeams(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    Fx::role($tenant, 'hr_custom');
    Fx::db()->table('role_permissions')->whereIn('permission_id', Fx::db()->table('permissions')->whereIn('action', TEAM_CODES)->pluck('id'))->delete();
    Fx::db()->table('permissions')->whereIn('action', TEAM_CODES)->delete();

    return $tenant;
}

it('gives the team permissions to the Admin and Member that exist already, at their default scope, and to no other role', function () {
    $tenant = workspaceBeforeTeams();
    expect(teamGrantsByRole($tenant))->toBe([]);

    $result = app(SyncPermissions::class)(PermissionCatalog::all());

    expect($result->created)->toEqualCanonicalizing(TEAM_CODES)
        ->and(teamGrantsByRole($tenant))->toBe([
            'admin' => ['team.create' => 'TENANT', 'team.delete' => 'TENANT', 'team.manage_members' => 'TENANT', 'team.update' => 'TENANT', 'team.view' => 'TENANT'],
            'member' => ['team.view' => 'TEAM'],
        ]);
})->group('db', 'rbac', 'tenant');

it('does not give one back to a workspace that took it away', function () {
    $tenant = workspaceBeforeTeams();
    app(SyncPermissions::class)(PermissionCatalog::all());
    // The workspace takes team.delete away from its Admin; a later sync finds nothing new and must not put it back.
    Fx::db()->table('role_permissions')
        ->where('tenant_id', $tenant)
        ->where('role_id', Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'admin')->value('id'))
        ->where('permission_id', Fx::db()->table('permissions')->where('action', 'team.delete')->value('id'))
        ->delete();

    $again = app(SyncPermissions::class)(PermissionCatalog::all());

    expect($again->changedNothing())->toBeTrue()
        ->and(array_keys(teamGrantsByRole($tenant)['admin']))->not->toContain('team.delete');
})->group('db', 'rbac', 'tenant');

it('refuses, in the use case itself, to make a team in a department that is gone', function () {
    $tenant = Fx::tenant();
    $department = Fx::department($tenant, 'GONE');
    Fx::db()->table('departments')->where('id', $department)->update(['deleted_at' => now()]);

    // The request layer checks the department too; this is the second check, taken under the structure lock, for a
    // department that was deleted between the two.
    expect(fn () => TenantRun::as($tenant, fn () => app(ManageTeams::class)->create('Late', $department)))
        ->toThrow(BusinessException::class, 'The department does not exist.')
        ->and(Fx::db()->table('teams')->count())->toBe(0);
})->group('db', 'tenant');
