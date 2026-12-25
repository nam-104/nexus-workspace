<?php

namespace App\Modules\Authorization\Domain;

use App\Shared\Contracts\DataScope;
use LogicException;

/**
 * Every permission of the application. This list is the source of truth: authorization:sync-permissions copies it into
 * the permissions table (after every migration as well), and a code removed from here is marked deprecated there,
 * never deleted silently.
 *
 * Defaults are what a new Admin or Member role receives, and what existing ones receive when a permission first
 * appears. A permission a workspace later removed from its role is never granted back.
 */
final class PermissionCatalog
{
    /** @var list<PermissionDefinition>|null */
    private static ?array $definitions = null;

    /**
     * @return list<PermissionDefinition>
     */
    public static function all(): array
    {
        return self::$definitions ??= self::check([
            // Workspace and members
            self::onOff('workspace.view', 'View the workspace profile', member: true),
            self::onOff('workspace.update', 'Change the workspace profile'),
            self::onOff('member.view', 'List the members of the workspace', member: true),
            self::onOff('member.invite', 'Invite people to the workspace'),
            self::onOff('member.update', 'Change the status of a member'),
            self::onOff('member.remove', 'Remove a member from the workspace'),

            // Roles
            self::onOff('role.view', 'List roles and their permissions'),
            self::onOff('role.create', 'Create a role'),
            self::onOff('role.update', 'Change the name or the permissions of a role'),
            self::onOff('role.delete', 'Delete a role'),
            self::onOff('role.assign', 'Give roles to members or take them away'),

            // Integrations
            self::onOff('integration_token.manage', 'Issue and revoke integration tokens'),

            // Organization (Phase 2)
            self::data('department.view', 'View departments', member: DataScope::Own),
            self::data('department.create', 'Create departments'),
            self::data('department.update', 'Change departments'),
            self::data('department.delete', 'Delete departments'),

            // Positions (P2-02): job titles belong to no department, so these are on/off, not scoped
            self::onOff('position.view', 'View positions', member: true),
            self::onOff('position.create', 'Create positions'),
            self::onOff('position.update', 'Change positions'),
            self::onOff('position.delete', 'Delete positions'),

            // Teams (P2-04): a team belongs to a department; everybody sees the teams they are in, the rest is managed from
            // the department. No OWN: a team has no owner, and OWN would fall back to every team of the department.
            self::data('team.view', 'View teams and who is in them', member: DataScope::Team, scopes: PermissionDefinition::TEAM_SCOPES),
            self::data('team.create', 'Create teams', scopes: PermissionDefinition::DEPARTMENT_SCOPES),
            self::data('team.update', 'Rename teams', scopes: PermissionDefinition::TEAM_SCOPES),
            self::data('team.delete', 'Delete teams', scopes: PermissionDefinition::DEPARTMENT_SCOPES),
            self::data('team.manage_members', 'Put people in teams and take them out', scopes: PermissionDefinition::TEAM_SCOPES),

            // Project workspaces (P3-01): groups of projects inside the tenant, not the tenant itself (workspace.* above).
            // Creating one is on/off; the rest reaches the workspaces the person is a member of (PARTICIPANT) or all of them
            // (TENANT). What a member may do inside a workspace also depends on their role there (owner, member, viewer).
            self::onOff('project_workspace.create', 'Create project workspaces'),
            self::data('project_workspace.view', 'View project workspaces and who is in them', member: DataScope::Participant, scopes: PermissionDefinition::WORKSPACE_SCOPES),
            self::data('project_workspace.update', 'Change project workspaces', member: DataScope::Participant, scopes: PermissionDefinition::WORKSPACE_SCOPES),
            self::data('project_workspace.delete', 'Delete project workspaces', member: DataScope::Participant, scopes: PermissionDefinition::WORKSPACE_SCOPES),
            self::data('project_workspace.manage_members', 'Put people in project workspaces and take them out', member: DataScope::Participant, scopes: PermissionDefinition::WORKSPACE_SCOPES),

            // Projects (P3-02), each in one project workspace. PARTICIPANT reaches the projects the person is a member of
            // and every project of a workspace they own; creating one asks it of the workspace (owner or member there).
            // Changing a project or its people also depends on the role in it (manager) or in its workspace (owner).
            self::data('project.create', 'Create projects', member: DataScope::Participant, scopes: PermissionDefinition::PROJECT_SCOPES),
            self::data('project.view', 'View projects and who is in them', member: DataScope::Participant, scopes: PermissionDefinition::PROJECT_SCOPES),
            self::data('project.update', 'Change projects, their status and whether they are archived', member: DataScope::Participant, scopes: PermissionDefinition::PROJECT_SCOPES),
            self::data('project.delete', 'Delete projects', member: DataScope::Participant, scopes: PermissionDefinition::PROJECT_SCOPES),
            self::data('project.manage_members', 'Put people in projects and take them out', member: DataScope::Participant, scopes: PermissionDefinition::PROJECT_SCOPES),

            // Tasks (P3-03), each in one project. OWN reaches the tasks the person made or is given, within the projects
            // they reach; PARTICIPANT the tasks of those projects. What a member may do also depends on their role in the
            // project: a VIEWER only looks, a MEMBER changes any task but deletes only the ones they made.
            self::data('task.create', 'Create tasks', member: DataScope::Participant, scopes: PermissionDefinition::TASK_SCOPES),
            self::data('task.view', 'View tasks', member: DataScope::Participant, scopes: PermissionDefinition::TASK_SCOPES),
            self::data('task.update', 'Change tasks, their status, who they are given to and their labels', member: DataScope::Participant, scopes: PermissionDefinition::TASK_SCOPES),
            self::data('task.delete', 'Delete tasks', member: DataScope::Participant, scopes: PermissionDefinition::TASK_SCOPES),

            // Comments (P3-06) on tasks and projects. On/off: which ones is decided by task.view and project.view, and by the
            // role in the project (a VIEWER only reads). Seeing the task or the project is seeing its comments; people change
            // and delete their own. Moderating is deleting those of others.
            self::onOff('comment.create', 'Comment on tasks and projects', member: true),
            self::onOff('comment.moderate', 'Delete the comments of others'),

            // Files (P3-08) attached to tasks, projects and comments. On/off like comments: seeing the task or the project
            // is seeing its files; people remove their own. Moderating is removing those of others.
            self::onOff('attachment.create', 'Attach files to tasks, projects and comments', member: true),
            self::onOff('attachment.moderate', 'Remove the files of others'),

            // Employees (Phase 2). Salary, contract and personal data are confidential: no built-in role but Owner holds
            // them (P2-03). A workspace gives them out by hand, in a role of its own, and only someone who holds them can.
            self::data('employee.view', 'View employee records', member: DataScope::Own, scopes: PermissionDefinition::EMPLOYEE_SCOPES),
            self::data('employee.create', 'Create employee records', scopes: PermissionDefinition::EMPLOYEE_SCOPES),
            self::data('employee.update', 'Change employee records', scopes: PermissionDefinition::EMPLOYEE_SCOPES),
            self::data('employee.delete', 'Delete employee records', scopes: PermissionDefinition::EMPLOYEE_SCOPES),
            // P2-08: handing a file of people in or out is not the same as seeing or creating one of them. On/off: which
            // rows an import may create and an export may show is still decided by employee.create and employee.view.
            self::onOff('employee.import', 'Import employee records from a CSV file'),
            self::onOff('employee.export', 'Export employee records to a CSV file'),
            self::data('employee.salary.view', 'View salary', ownerOnly: true, scopes: PermissionDefinition::EMPLOYEE_SCOPES),
            self::data('employee.salary.update', 'Change salary', ownerOnly: true, scopes: PermissionDefinition::EMPLOYEE_SCOPES),
            self::data('employee.contract.view', 'View employment contracts', ownerOnly: true, scopes: PermissionDefinition::EMPLOYEE_SCOPES),
            self::data('employee.contract.update', 'Change employment contracts', ownerOnly: true, scopes: PermissionDefinition::EMPLOYEE_SCOPES),
            self::data('employee.personal_data.view', 'View personal data (ID number, address, bank account)', ownerOnly: true, scopes: PermissionDefinition::EMPLOYEE_SCOPES),
            self::data('employee.personal_data.update', 'Change personal data', ownerOnly: true, scopes: PermissionDefinition::EMPLOYEE_SCOPES),

            // Audit (P1-12)
            self::onOff('audit.view', 'Read the audit log'),
        ]);
    }

    public static function find(string $code): ?PermissionDefinition
    {
        foreach (self::all() as $definition) {
            if ($definition->code === $code) {
                return $definition;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_map(fn (PermissionDefinition $d) => $d->code, self::all());
    }

    /** An on/off permission: Admin always gets it, Member only when asked. */
    private static function onOff(string $code, string $description, bool $member = false): PermissionDefinition
    {
        $defaults = [SystemRole::Admin->value => DataScope::Tenant];
        if ($member) {
            $defaults[SystemRole::Member->value] = DataScope::Tenant;
        }

        return new PermissionDefinition($code, $description, false, $defaults);
    }

    /**
     * A data permission: Admin gets it for the whole workspace, Member at the given scope (if any). With $ownerOnly no
     * built-in role gets it by default (the owner flag still grants it). $scopes names the scopes it offers (null: the usual).
     *
     * @param  list<DataScope>|null  $scopes
     */
    private static function data(string $code, string $description, ?DataScope $member = null, bool $ownerOnly = false, ?array $scopes = null): PermissionDefinition
    {
        if ($ownerOnly) {
            return new PermissionDefinition($code, $description, true, [], $scopes);
        }

        $defaults = [SystemRole::Admin->value => DataScope::Tenant];
        if ($member !== null) {
            $defaults[SystemRole::Member->value] = $member;
        }

        return new PermissionDefinition($code, $description, true, $defaults, $scopes);
    }

    /**
     * @param  list<PermissionDefinition>  $definitions
     * @return list<PermissionDefinition>
     */
    private static function check(array $definitions): array
    {
        $codes = array_map(fn (PermissionDefinition $d) => $d->code, $definitions);

        if (count($codes) !== count(array_unique($codes))) {
            throw new LogicException('The permission catalog lists a code twice.');
        }

        return $definitions;
    }
}
