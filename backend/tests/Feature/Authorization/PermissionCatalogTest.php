<?php

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Domain\PermissionDefinition;
use App\Modules\Authorization\Domain\SystemRole;
use App\Shared\Contracts\DataScope;

// Task P1-10 (step 10.1): the permission catalog in code, the source of truth of the permissions table.

it('names every permission object.action, once', function () {
    $codes = PermissionCatalog::codes();

    expect($codes)->toHaveCount(count(array_unique($codes)))
        ->and($codes)->each->toMatch('/^[a-z][a-z_]*(\.[a-z][a-z_]*)+$/');
})->group('rbac');

it('lists the permissions agreed in the plan, including the three sensitive pairs', function () {
    expect(PermissionCatalog::codes())->toEqualCanonicalizing([
        'workspace.view', 'workspace.update', 'member.view', 'member.invite', 'member.update', 'member.remove',
        'role.view', 'role.create', 'role.update', 'role.delete', 'role.assign',
        'integration_token.manage',
        'department.view', 'department.create', 'department.update', 'department.delete',
        'position.view', 'position.create', 'position.update', 'position.delete',
        'team.view', 'team.create', 'team.update', 'team.delete', 'team.manage_members',
        'project_workspace.create', 'project_workspace.view', 'project_workspace.update', 'project_workspace.delete', 'project_workspace.manage_members',
        'project.create', 'project.view', 'project.update', 'project.delete', 'project.manage_members',
        'task.create', 'task.view', 'task.update', 'task.delete',
        'comment.create', 'comment.moderate',
        'attachment.create', 'attachment.moderate',
        'employee.view', 'employee.create', 'employee.update', 'employee.delete', 'employee.import', 'employee.export',
        'employee.salary.view', 'employee.salary.update', 'employee.contract.view', 'employee.contract.update',
        'employee.personal_data.view', 'employee.personal_data.update',
        'audit.view',
    ]);
})->group('rbac');

it('gives a data scope only to business data permissions', function () {
    // Importing and exporting a file are on/off: which rows they reach is decided by employee.create and employee.view.
    $onOff = ['employee.import', 'employee.export', 'project_workspace.create'];

    foreach (PermissionCatalog::all() as $definition) {
        $business = in_array($definition->module(), ['department', 'team', 'employee', 'project_workspace', 'project', 'task'], true) && ! in_array($definition->code, $onOff, true);

        expect($definition->scoped)->toBe($business, $definition->code)
            ->and($definition->allowedScopes())->toBe(match (in_array($definition->code, $onOff, true) ? 'on-off' : $definition->module()) {
                'employee' => [DataScope::Own, DataScope::Team, DataScope::Department, DataScope::Tenant], // the people of my teams
                'department' => [DataScope::Own, DataScope::Department, DataScope::Tenant],
                'project_workspace' => [DataScope::Participant, DataScope::Tenant], // the workspaces I am in, or all
                'project' => [DataScope::Participant, DataScope::Tenant], // the projects I am in or own the workspace of, or all
                'task' => [DataScope::Own, DataScope::Participant, DataScope::Tenant], // mine (in my projects), my projects', or all
                'team' => match ($definition->code) {
                    'team.create', 'team.delete' => [DataScope::Department, DataScope::Tenant], // a team to make is not there yet
                    default => [DataScope::Team, DataScope::Department, DataScope::Tenant], // never OWN: a team has no owner
                },
                default => [DataScope::Tenant],
            });
    }
})->group('rbac');

/** Held by no built-in role but Owner (P2-03): a workspace gives them out by hand, in a role of its own. */
const CONFIDENTIAL_EMPLOYEE_PERMISSIONS = [
    'employee.salary.view', 'employee.salary.update',
    'employee.contract.view', 'employee.contract.update',
    'employee.personal_data.view', 'employee.personal_data.update',
];

it('gives Admin every permission for the whole workspace but the confidential ones, and never lists the owner', function () {
    foreach (PermissionCatalog::all() as $definition) {
        $expected = in_array($definition->code, CONFIDENTIAL_EMPLOYEE_PERMISSIONS, true) ? null : DataScope::Tenant;

        expect($definition->defaultFor(SystemRole::Admin))->toBe($expected, $definition->code)
            ->and($definition->defaultFor(SystemRole::Owner))->toBeNull();
    }
})->group('rbac');

it('gives no built-in role the salary, contract and personal data of employees', function () {
    foreach (CONFIDENTIAL_EMPLOYEE_PERMISSIONS as $code) {
        $definition = PermissionCatalog::find($code);

        expect($definition)->not->toBeNull()
            ->and($definition?->defaults)->toBe([], $code);
    }
})->group('rbac', 'sec');

it('gives Member only viewing permissions, data ones about its own records', function () {
    $member = [];
    foreach (PermissionCatalog::all() as $definition) {
        if (($scope = $definition->defaultFor(SystemRole::Member)) !== null) {
            $member[$definition->code] = $scope;
        }
    }

    expect($member)->toBe([
        'workspace.view' => DataScope::Tenant,
        'member.view' => DataScope::Tenant,
        'department.view' => DataScope::Own,
        'position.view' => DataScope::Tenant,
        'team.view' => DataScope::Team,
        'project_workspace.view' => DataScope::Participant,
        'project_workspace.update' => DataScope::Participant, // as the owner of a workspace; see WorkspacePolicy
        'project_workspace.delete' => DataScope::Participant,
        'project_workspace.manage_members' => DataScope::Participant,
        'project.create' => DataScope::Participant, // in a workspace they own or are a member of
        'project.view' => DataScope::Participant,
        'project.update' => DataScope::Participant, // as the manager of a project or the owner of its workspace
        'project.delete' => DataScope::Participant,
        'project.manage_members' => DataScope::Participant,
        'task.create' => DataScope::Participant,
        'task.view' => DataScope::Participant,
        'task.update' => DataScope::Participant, // any task of the project for a MEMBER; a VIEWER only looks
        'task.delete' => DataScope::Participant, // the tasks they made, for a MEMBER
        'comment.create' => DataScope::Tenant, // on/off: which tasks and projects is decided by task.view and project.view
        'attachment.create' => DataScope::Tenant, // on/off, like comments
        'employee.view' => DataScope::Own,
    ]);
})->group('rbac');

it('finds a permission by its code', function () {
    expect(PermissionCatalog::find('employee.salary.view')?->module())->toBe('employee')
        ->and(PermissionCatalog::find('integration_token.manage')?->module())->toBe('integration_token')
        ->and(PermissionCatalog::find('employee.salary'))->toBeNull()
        ->and(PermissionCatalog::find('EMPLOYEE.VIEW'))->toBeNull();
})->group('rbac');

it('rejects a malformed permission definition', function (string $code, bool $scoped, array $defaults) {
    expect(fn () => new PermissionDefinition($code, 'x', $scoped, $defaults))->toThrow(InvalidArgumentException::class);
})->with([
    'no action' => ['employee', false, []],
    'upper case' => ['Employee.view', false, []],
    'wildcard' => ['employee.*', false, []],
    'empty part' => ['employee..view', false, []],
    'trailing dot' => ['employee.view.', false, []],
    'space' => ['employee.view ', false, []],
    'digit first' => ['employee.1view', false, []],
    'too long' => ['employee.'.str_repeat('a', 92), false, []],
    'module too long' => [str_repeat('a', 51).'.view', false, []],
    'owner default' => ['workspace.view', false, ['owner' => DataScope::Tenant]],
    'unknown role' => ['workspace.view', false, ['guest' => DataScope::Tenant]],
    'scope on an on/off permission' => ['workspace.view', false, ['member' => DataScope::Own]],
    'scope a data permission does not offer' => ['department.view', true, ['member' => DataScope::Team]],
])->group('rbac');

it('accepts the longest codes the table can hold', function () {
    expect((new PermissionDefinition('employee.'.str_repeat('a', 91), 'x'))->code)->toHaveLength(100)
        ->and((new PermissionDefinition(str_repeat('a', 50).'.view', 'x'))->module())->toHaveLength(50);
})->group('rbac');

it('orders data scopes from narrow to wide', function () {
    expect(DataScope::widest(DataScope::Own, DataScope::Tenant, DataScope::Department))->toBe(DataScope::Tenant)
        ->and(DataScope::widest(DataScope::Department, DataScope::Own))->toBe(DataScope::Department)
        ->and(DataScope::widest(DataScope::Team, DataScope::Participant))->toBe(DataScope::Team)
        ->and(DataScope::widest(DataScope::Own))->toBe(DataScope::Own)
        ->and(DataScope::Tenant->covers(DataScope::Department))->toBeTrue()
        ->and(DataScope::Department->covers(DataScope::Department))->toBeTrue()
        ->and(DataScope::Department->covers(DataScope::Tenant))->toBeFalse()
        ->and(array_map(fn (DataScope $s) => $s->rank(), DataScope::cases()))->toBe([1, 2, 3, 4, 5]);
})->group('rbac');
