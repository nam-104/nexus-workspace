<?php

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P3-01: a tenant made before the project workspace permissions existed receives them when the migrations run (the
// sync of the permission catalog grants a new permission, with its default scope, to the built-in Admin and Member of
// every tenant), and leaves what the tenant configured alone.

const PROJECT_WORKSPACE_CODES = ['project_workspace.create', 'project_workspace.view', 'project_workspace.update', 'project_workspace.delete', 'project_workspace.manage_members'];

/**
 * The scope each role of the tenant holds for the project workspace permissions, per role code.
 *
 * @return array<string, array<string, string>>
 */
function projectWorkspaceGrantsByRole(string $tenant): array
{
    $rows = Fx::db()->table('role_permissions as rp')
        ->join('roles as r', 'r.id', '=', 'rp.role_id')
        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->where('rp.tenant_id', $tenant)
        ->whereIn('p.action', PROJECT_WORKSPACE_CODES)
        ->orderBy('p.action')
        ->get(['r.code as role', 'p.action as action', 'rp.data_scope as scope']);

    $byRole = [];
    foreach ($rows as $row) {
        $byRole[(string) $row->role][(string) $row->action] = (string) $row->scope;
    }
    ksort($byRole);

    return $byRole;
}

/** A tenant as it was before P3-01: its roles hold nothing about project workspaces, and the catalog has no such rows. */
function tenantBeforeProjectWorkspaces(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    Fx::role($tenant, 'pm_custom');
    Fx::db()->table('role_permissions')->whereIn('permission_id', Fx::db()->table('permissions')->whereIn('action', PROJECT_WORKSPACE_CODES)->pluck('id'))->delete();
    Fx::db()->table('permissions')->whereIn('action', PROJECT_WORKSPACE_CODES)->delete();

    return $tenant;
}

it('gives the project workspace permissions to the Admin and Member that exist already, at their default scope, and to no other role', function () {
    $tenant = tenantBeforeProjectWorkspaces();
    expect(projectWorkspaceGrantsByRole($tenant))->toBe([]);

    $result = app(SyncPermissions::class)(PermissionCatalog::all());

    expect($result->created)->toEqualCanonicalizing(PROJECT_WORKSPACE_CODES)
        ->and(projectWorkspaceGrantsByRole($tenant))->toBe([
            'admin' => [
                'project_workspace.create' => 'TENANT', 'project_workspace.delete' => 'TENANT', 'project_workspace.manage_members' => 'TENANT',
                'project_workspace.update' => 'TENANT', 'project_workspace.view' => 'TENANT',
            ],
            'member' => [
                'project_workspace.delete' => 'PARTICIPANT', 'project_workspace.manage_members' => 'PARTICIPANT',
                'project_workspace.update' => 'PARTICIPANT', 'project_workspace.view' => 'PARTICIPANT',
            ],
        ]);
})->group('db', 'rbac', 'tenant');

it('does not give a project workspace permission back to a tenant that took it away', function () {
    $tenant = tenantBeforeProjectWorkspaces();
    app(SyncPermissions::class)(PermissionCatalog::all());
    // The tenant takes project_workspace.delete away from its Member; a later sync finds nothing new and must not put it back.
    Fx::db()->table('role_permissions')
        ->where('tenant_id', $tenant)
        ->where('role_id', Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'member')->value('id'))
        ->where('permission_id', Fx::db()->table('permissions')->where('action', 'project_workspace.delete')->value('id'))
        ->delete();

    $again = app(SyncPermissions::class)(PermissionCatalog::all());

    expect($again->changedNothing())->toBeTrue()
        ->and(array_keys(projectWorkspaceGrantsByRole($tenant)['member']))->not->toContain('project_workspace.delete');
})->group('db', 'rbac', 'tenant');
