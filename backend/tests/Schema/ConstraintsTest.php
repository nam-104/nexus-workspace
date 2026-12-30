<?php

use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-03: composite foreign keys, partial unique indexes (soft delete) and CHECK constraints.
// Rows are seeded through the BYPASSRLS connection so row-level security never explains a result.

const FOREIGN_KEY_VIOLATION = '23503';
const UNIQUE_VIOLATION = '23505';
const CHECK_VIOLATION = '23514';
const RESTRICT_VIOLATION = '23001';

it('rejects a reference to another tenant on every composite foreign key', function (string $name, Closure $crossTenant, Closure $sameTenant) {
    $a = Fx::tenant();
    $b = Fx::tenant();

    // Control, in a tenant of its own (the codes would otherwise collide): the same reference inside one tenant
    // is accepted, so the failure below is caused by the tenant mismatch and nothing else.
    expect(Fx::sqlState(fn () => $sameTenant(Fx::tenant())))->toBeNull($name.' (same tenant)');

    expect(Fx::sqlState(fn () => $crossTenant($a, $b)))->toBe(FOREIGN_KEY_VIOLATION, $name);
})->with([
    'departments.parent_id' => [
        'departments.parent_id',
        fn (string $a, string $b) => Fx::department($b, 'CHILD', Fx::department($a, 'PARENT')),
        fn (string $a) => Fx::department($a, 'CHILD', Fx::department($a, 'PARENT')),
    ],
    'employees.department_id' => [
        'employees.department_id',
        fn (string $a, string $b) => Fx::employee($b, 'E-1', Fx::department($a)),
        fn (string $a) => Fx::employee($a, 'E-1', Fx::department($a)),
    ],
    'employees.position_id' => [
        'employees.position_id',
        fn (string $a, string $b) => Fx::employee($b, 'E-1', null, Fx::position($a)),
        fn (string $a) => Fx::employee($a, 'E-1', null, Fx::position($a)),
    ],
    'teams.department_id' => [
        'teams.department_id',
        fn (string $a, string $b) => Fx::team($b, Fx::department($a)),
        fn (string $a) => Fx::team($a, Fx::department($a)),
    ],
    'team_members.team_id' => [
        'team_members.team_id',
        fn (string $a, string $b) => Fx::teamMember($b, Fx::team($a, Fx::department($a)), Fx::employee($b)),
        fn (string $a) => Fx::teamMember($a, Fx::team($a, Fx::department($a)), Fx::employee($a)),
    ],
    'team_members.employee_id' => [
        'team_members.employee_id',
        fn (string $a, string $b) => Fx::teamMember($b, Fx::team($b, Fx::department($b)), Fx::employee($a)),
        fn (string $a) => Fx::teamMember($a, Fx::team($a, Fx::department($a)), Fx::employee($a)),
    ],
    'workspace_members.workspace_id' => [
        'workspace_members.workspace_id',
        fn (string $a, string $b) => Fx::workspaceMember($b, Fx::workspace($a), Fx::membership($b, Fx::user())),
        fn (string $a) => Fx::workspaceMember($a, Fx::workspace($a), Fx::membership($a, Fx::user())),
    ],
    'workspace_members.tenant_user_id' => [
        'workspace_members.tenant_user_id',
        fn (string $a, string $b) => Fx::workspaceMember($b, Fx::workspace($b), Fx::membership($a, Fx::user())),
        fn (string $a) => Fx::workspaceMember($a, Fx::workspace($a), Fx::membership($a, Fx::user())),
    ],
    'projects.workspace_id' => [
        'projects.workspace_id',
        fn (string $a, string $b) => Fx::project($b, Fx::workspace($a)),
        fn (string $a) => Fx::project($a, Fx::workspace($a)),
    ],
    'project_members.project_id' => [
        'project_members.project_id',
        fn (string $a, string $b) => Fx::projectMember($b, Fx::project($a, Fx::workspace($a)), Fx::membership($b, Fx::user())),
        fn (string $a) => Fx::projectMember($a, Fx::project($a, Fx::workspace($a)), Fx::membership($a, Fx::user())),
    ],
    'project_members.tenant_user_id' => [
        'project_members.tenant_user_id',
        fn (string $a, string $b) => Fx::projectMember($b, Fx::project($b, Fx::workspace($b)), Fx::membership($a, Fx::user())),
        fn (string $a) => Fx::projectMember($a, Fx::project($a, Fx::workspace($a)), Fx::membership($a, Fx::user())),
    ],
    'tasks.project_id' => [
        'tasks.project_id',
        fn (string $a, string $b) => Fx::task($b, Fx::project($a, Fx::workspace($a))),
        fn (string $a) => Fx::task($a, Fx::project($a, Fx::workspace($a))),
    ],
    'tasks.parent_task_id' => [
        'tasks.parent_task_id',
        fn (string $a, string $b) => Fx::task($b, Fx::project($b, Fx::workspace($b)), ['parent_task_id' => Fx::task($a, Fx::project($a, Fx::workspace($a)))]),
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::task($a, $project, ['parent_task_id' => Fx::task($a, $project)]);
        },
    ],
    'tasks.assignee_tenant_user_id' => [
        'tasks.assignee_tenant_user_id',
        fn (string $a, string $b) => Fx::task($b, Fx::project($b, Fx::workspace($b)), ['assignee_tenant_user_id' => Fx::membership($a, Fx::user())]),
        fn (string $a) => Fx::task($a, Fx::project($a, Fx::workspace($a)), ['assignee_tenant_user_id' => Fx::membership($a, Fx::user())]),
    ],
    'project_columns.project_id' => [
        'project_columns.project_id',
        fn (string $a, string $b) => Fx::projectColumn($b, Fx::project($a, Fx::workspace($a)), 'Khác'),
        fn (string $a) => Fx::projectColumn($a, Fx::project($a, Fx::workspace($a)), 'Khác'),
    ],
    'tasks.column_id' => [
        'tasks.column_id',
        fn (string $a, string $b) => Fx::task($b, Fx::project($b, Fx::workspace($b)), ['column_id' => Fx::columnOf(Fx::project($a, Fx::workspace($a)), 'TODO')]),
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::task($a, $project, ['column_id' => Fx::columnOf($project, 'TODO')]);
        },
    ],
    'sprints.project_id' => [
        'sprints.project_id',
        fn (string $a, string $b) => Fx::sprint($b, Fx::project($a, Fx::workspace($a))),
        fn (string $a) => Fx::sprint($a, Fx::project($a, Fx::workspace($a))),
    ],
    'tasks.sprint_id' => [
        'tasks.sprint_id',
        fn (string $a, string $b) => Fx::task($b, Fx::project($b, Fx::workspace($b)), ['sprint_id' => Fx::sprint($a, Fx::project($a, Fx::workspace($a)))]),
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::task($a, $project, ['sprint_id' => Fx::sprint($a, $project)]);
        },
    ],
    'sprint_task_events.sprint_id' => [
        'sprint_task_events.sprint_id',
        function (string $a, string $b) {
            $mine = Fx::project($b, Fx::workspace($b));
            Fx::sprintTaskEvent($b, $mine, Fx::sprint($a, Fx::project($a, Fx::workspace($a))), Fx::task($b, $mine));
        },
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::sprintTaskEvent($a, $project, Fx::sprint($a, $project), Fx::task($a, $project));
        },
    ],
    'sprint_task_events.task_id' => [
        'sprint_task_events.task_id',
        function (string $a, string $b) {
            $mine = Fx::project($b, Fx::workspace($b));
            Fx::sprintTaskEvent($b, $mine, Fx::sprint($b, $mine), Fx::task($a, Fx::project($a, Fx::workspace($a))));
        },
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::sprintTaskEvent($a, $project, Fx::sprint($a, $project), Fx::task($a, $project));
        },
    ],
    'comments.project_id' => [
        'comments.project_id',
        fn (string $a, string $b) => Fx::comment($b, Fx::project($a, Fx::workspace($a))),
        fn (string $a) => Fx::comment($a, Fx::project($a, Fx::workspace($a))),
    ],
    'comments.task_id' => [
        'comments.task_id',
        fn (string $a, string $b) => Fx::comment($b, Fx::project($b, Fx::workspace($b)), ['task_id' => Fx::task($a, Fx::project($a, Fx::workspace($a)))]),
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::comment($a, $project, ['task_id' => Fx::task($a, $project)]);
        },
    ],
    'comments.parent_comment_id' => [
        'comments.parent_comment_id',
        fn (string $a, string $b) => Fx::comment($b, Fx::project($b, Fx::workspace($b)), ['parent_comment_id' => Fx::comment($a, Fx::project($a, Fx::workspace($a)))]),
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::comment($a, $project, ['parent_comment_id' => Fx::comment($a, $project)]);
        },
    ],
    'notifications.tenant_user_id' => [
        'notifications.tenant_user_id',
        fn (string $a, string $b) => Fx::notification($b, Fx::membership($a, Fx::user()), $p = Fx::project($b, Fx::workspace($b)), ['task_id' => Fx::task($b, $p)]),
        fn (string $a) => Fx::notification($a, Fx::membership($a, Fx::user()), $p = Fx::project($a, Fx::workspace($a)), ['task_id' => Fx::task($a, $p)]),
    ],
    'notifications.project_id' => [
        'notifications.project_id',
        fn (string $a, string $b) => Fx::notification($b, Fx::membership($b, Fx::user()), $p = Fx::project($a, Fx::workspace($a)), ['type' => 'comment_mentioned', 'comment_id' => Fx::comment($a, $p)]),
        fn (string $a) => Fx::notification($a, Fx::membership($a, Fx::user()), $p = Fx::project($a, Fx::workspace($a)), ['type' => 'comment_mentioned', 'comment_id' => Fx::comment($a, $p)]),
    ],
    'notifications.task_id' => [
        'notifications.task_id',
        fn (string $a, string $b) => Fx::notification($b, Fx::membership($b, Fx::user()), Fx::project($b, Fx::workspace($b)), ['task_id' => Fx::task($a, Fx::project($a, Fx::workspace($a)))]),
        fn (string $a) => Fx::notification($a, Fx::membership($a, Fx::user()), $p = Fx::project($a, Fx::workspace($a)), ['task_id' => Fx::task($a, $p)]),
    ],
    'notifications.comment_id' => [
        'notifications.comment_id',
        fn (string $a, string $b) => Fx::notification($b, Fx::membership($b, Fx::user()), Fx::project($b, Fx::workspace($b)), ['type' => 'comment_mentioned', 'comment_id' => Fx::comment($a, Fx::project($a, Fx::workspace($a)))]),
        fn (string $a) => Fx::notification($a, Fx::membership($a, Fx::user()), $p = Fx::project($a, Fx::workspace($a)), ['type' => 'comment_mentioned', 'comment_id' => Fx::comment($a, $p)]),
    ],
    'notification_preferences.tenant_user_id' => [
        'notification_preferences.tenant_user_id',
        fn (string $a, string $b) => Fx::notificationPreference($b, Fx::membership($a, Fx::user())),
        fn (string $a) => Fx::notificationPreference($a, Fx::membership($a, Fx::user())),
    ],
    'comment_mentions.comment_id' => [
        'comment_mentions.comment_id',
        fn (string $a, string $b) => Fx::commentMention($b, Fx::comment($a, Fx::project($a, Fx::workspace($a))), Fx::membership($b, Fx::user())),
        fn (string $a) => Fx::commentMention($a, Fx::comment($a, Fx::project($a, Fx::workspace($a))), Fx::membership($a, Fx::user())),
    ],
    'comment_mentions.tenant_user_id' => [
        'comment_mentions.tenant_user_id',
        fn (string $a, string $b) => Fx::commentMention($b, Fx::comment($b, Fx::project($b, Fx::workspace($b))), Fx::membership($a, Fx::user())),
        fn (string $a) => Fx::commentMention($a, Fx::comment($a, Fx::project($a, Fx::workspace($a))), Fx::membership($a, Fx::user())),
    ],
    'activities.project_id' => [
        'activities.project_id',
        fn (string $a, string $b) => Fx::activity($b, Fx::project($a, Fx::workspace($a))),
        fn (string $a) => Fx::activity($a, Fx::project($a, Fx::workspace($a))),
    ],
    'activities.task_id' => [
        'activities.task_id',
        fn (string $a, string $b) => Fx::activity($b, Fx::project($b, Fx::workspace($b)), ['task_id' => Fx::task($a, Fx::project($a, Fx::workspace($a)))]),
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::activity($a, $project, ['task_id' => Fx::task($a, $project)]);
        },
    ],
    'activities.batch_id' => [
        'activities.batch_id',
        function (string $a, string $b) {
            $project = Fx::project($b, Fx::workspace($b));
            Fx::activity($b, $project, ['task_id' => Fx::task($b, $project), 'batch_id' => Fx::activity($a, Fx::project($a, Fx::workspace($a)))]);
        },
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::activity($a, $project, ['task_id' => Fx::task($a, $project), 'batch_id' => Fx::activity($a, $project)]);
        },
    ],
    'attachments.project_id' => [
        'attachments.project_id',
        fn (string $a, string $b) => Fx::attachment($b, Fx::project($a, Fx::workspace($a))),
        fn (string $a) => Fx::attachment($a, Fx::project($a, Fx::workspace($a))),
    ],
    'attachments.task_id' => [
        'attachments.task_id',
        fn (string $a, string $b) => Fx::attachment($b, Fx::project($b, Fx::workspace($b)), ['task_id' => Fx::task($a, Fx::project($a, Fx::workspace($a)))]),
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::attachment($a, $project, ['task_id' => Fx::task($a, $project)]);
        },
    ],
    'attachments.comment_id' => [
        'attachments.comment_id',
        fn (string $a, string $b) => Fx::attachment($b, Fx::project($b, Fx::workspace($b)), ['comment_id' => Fx::comment($a, Fx::project($a, Fx::workspace($a)))]),
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::attachment($a, $project, ['comment_id' => Fx::comment($a, $project)]);
        },
    ],
    'project_labels.project_id' => [
        'project_labels.project_id',
        fn (string $a, string $b) => Fx::projectLabel($b, Fx::project($a, Fx::workspace($a))),
        fn (string $a) => Fx::projectLabel($a, Fx::project($a, Fx::workspace($a))),
    ],
    'task_labels.task_id' => [
        'task_labels.task_id',
        function (string $a, string $b) {
            $mine = Fx::project($b, Fx::workspace($b));
            Fx::taskLabel($b, $mine, Fx::task($a, Fx::project($a, Fx::workspace($a))), Fx::projectLabel($b, $mine));
        },
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::taskLabel($a, $project, Fx::task($a, $project), Fx::projectLabel($a, $project));
        },
    ],
    'task_labels.label_id' => [
        'task_labels.label_id',
        function (string $a, string $b) {
            $mine = Fx::project($b, Fx::workspace($b));
            Fx::taskLabel($b, $mine, Fx::task($b, $mine), Fx::projectLabel($a, Fx::project($a, Fx::workspace($a))));
        },
        function (string $a) {
            $project = Fx::project($a, Fx::workspace($a));
            Fx::taskLabel($a, $project, Fx::task($a, $project), Fx::projectLabel($a, $project));
        },
    ],
    'tenant_users.employee_id' => [
        'tenant_users.employee_id',
        fn (string $a, string $b) => Fx::membership($b, Fx::user(), 'ACTIVE', Fx::employee($a)),
        fn (string $a) => Fx::membership($a, Fx::user(), 'ACTIVE', Fx::employee($a)),
    ],
    'role_permissions.role_id' => [
        'role_permissions.role_id',
        fn (string $a, string $b) => Fx::db()->table('role_permissions')->insert(['tenant_id' => $b, 'role_id' => Fx::role($a), 'permission_id' => Fx::permission()]),
        fn (string $a) => Fx::db()->table('role_permissions')->insert(['tenant_id' => $a, 'role_id' => Fx::role($a), 'permission_id' => Fx::permission()]),
    ],
    'user_roles.role_id' => [
        'user_roles.role_id',
        fn (string $a, string $b) => Fx::db()->table('user_roles')->insert(['tenant_id' => $b, 'user_id' => Fx::user(), 'role_id' => Fx::role($a)]),
        fn (string $a) => Fx::db()->table('user_roles')->insert(['tenant_id' => $a, 'user_id' => Fx::user(), 'role_id' => Fx::role($a)]),
    ],
])->group('db', 'sec');

it('keeps a business key unique among live rows only (soft delete frees the key)', function (string $table, Closure $make) {
    $a = Fx::tenant();
    $b = Fx::tenant();

    $first = $make($a, 'K-1');

    // Two live rows with the same key in one tenant are refused ...
    expect(Fx::sqlState(fn () => $make($a, 'K-1')))->toBe(UNIQUE_VIOLATION);

    // ... the same key in another tenant is fine ...
    expect(Fx::sqlState(fn () => $make($b, 'K-1')))->toBeNull();

    // ... and once the first row is soft-deleted, the key can be used again.
    Fx::db()->table($table)->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => $make($a, 'K-1')))->toBeNull();
})->with([
    'departments.code' => ['departments', fn (string $tenant, string $key) => Fx::department($tenant, $key)],
    'employees.employee_code' => ['employees', fn (string $tenant, string $key) => Fx::employee($tenant, $key)],
    'positions.code' => ['positions', fn (string $tenant, string $key) => Fx::position($tenant, $key)],
])->group('db');

it('keeps a team name unique per department among live teams, ignoring case, and a member listed once', function () {
    $tenant = Fx::tenant();
    $eng = Fx::department($tenant, 'ENG');
    $ops = Fx::department($tenant, 'OPS');

    $first = Fx::team($tenant, $eng, 'Alpha');
    expect(Fx::sqlState(fn () => Fx::team($tenant, $eng, 'ALPHA')))->toBe(UNIQUE_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::team($tenant, $ops, 'Alpha')))->toBeNull();

    // A soft-deleted team frees its name.
    Fx::db()->table('teams')->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::team($tenant, $eng, 'alpha')))->toBeNull();

    $team = Fx::team($tenant, $ops, 'Beta');
    $employee = Fx::employee($tenant, 'E-1', $eng);
    Fx::teamMember($tenant, $team, $employee);
    // Across departments is allowed (the employee is in ENG, the team in OPS), twice in one team is not.
    expect(Fx::sqlState(fn () => Fx::teamMember($tenant, $team, $employee)))->toBe(UNIQUE_VIOLATION);
})->group('db');

it('keeps a workspace code unique among live workspaces, ignoring case, and a member listed once', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();

    $first = Fx::workspace($a, 'Core');
    expect(Fx::sqlState(fn () => Fx::workspace($a, 'CORE')))->toBe(UNIQUE_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::workspace($b, 'Core')))->toBeNull();

    // A soft-deleted workspace frees its code.
    Fx::db()->table('workspaces')->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::workspace($a, 'core')))->toBeNull();

    $workspace = Fx::workspace($a, 'Other');
    $member = Fx::membership($a, Fx::user());
    Fx::workspaceMember($a, $workspace, $member);
    expect(Fx::sqlState(fn () => Fx::workspaceMember($a, $workspace, $member, 'OWNER')))->toBe(UNIQUE_VIOLATION);
})->group('db');

it('accepts only the three roles of a workspace member', function () {
    $tenant = Fx::tenant();
    $workspace = Fx::workspace($tenant);

    foreach (['OWNER', 'MEMBER', 'VIEWER'] as $role) {
        expect(Fx::sqlState(fn () => Fx::workspaceMember($tenant, $workspace, Fx::membership($tenant, Fx::user()), $role)))->toBeNull($role);
    }
    foreach (['ADMIN', 'owner', ''] as $role) {
        expect(Fx::sqlState(fn () => Fx::workspaceMember($tenant, $workspace, Fx::membership($tenant, Fx::user()), $role)))->toBe(CHECK_VIOLATION, "role '{$role}'");
    }
})->group('db');

it('removes the members with their workspace and with their tenant membership, and keeps them when only soft-deleted', function () {
    $tenant = Fx::tenant();
    $workspace = Fx::workspace($tenant);
    $kept = Fx::membership($tenant, Fx::user());
    $gone = Fx::membership($tenant, Fx::user());
    Fx::workspaceMember($tenant, $workspace, $kept);
    Fx::workspaceMember($tenant, $workspace, $gone);

    // Soft delete is not a delete: the membership contract (step 1.2) is what skips these rows.
    Fx::db()->table('workspaces')->where('id', $workspace)->update(['deleted_at' => now()]);
    Fx::db()->table('tenant_users')->where('id', $gone)->update(['deleted_at' => now()]);
    expect(Fx::db()->table('workspace_members')->where('workspace_id', $workspace)->count())->toBe(2);

    Fx::db()->table('tenant_users')->where('id', $gone)->delete();
    expect(Fx::db()->table('workspace_members')->where('workspace_id', $workspace)->pluck('tenant_user_id')->all())->toBe([$kept]);

    Fx::db()->table('workspaces')->where('id', $workspace)->delete();
    expect(Fx::db()->table('workspace_members')->count())->toBe(0);
})->group('db');

it('keeps a project code unique in the tenant among live projects, ignoring case and the workspace, and a member listed once', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    $one = Fx::workspace($a, 'ONE');
    $two = Fx::workspace($a, 'TWO');

    $first = Fx::project($a, $one, 'Mob');
    // The code is the tenant's, not the workspace's: another workspace of the tenant cannot take it either.
    expect(Fx::sqlState(fn () => Fx::project($a, $two, 'MOB')))->toBe(UNIQUE_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::project($b, Fx::workspace($b), 'Mob')))->toBeNull();

    // A soft-deleted project frees its code; an archived one keeps it.
    Fx::db()->table('projects')->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::project($a, $two, 'mob')))->toBeNull();
    Fx::project($a, $one, 'OLD', 'ARCHIVED', 'COMPLETED');
    expect(Fx::sqlState(fn () => Fx::project($a, $two, 'old')))->toBe(UNIQUE_VIOLATION);

    $project = Fx::project($a, $one, 'OTHER');
    $member = Fx::membership($a, Fx::user());
    Fx::projectMember($a, $project, $member);
    expect(Fx::sqlState(fn () => Fx::projectMember($a, $project, $member, 'MANAGER')))->toBe(UNIQUE_VIOLATION);
})->group('db');

it('accepts only the five statuses of a project, and a status to go back to only while it is archived', function (string $status, ?string $before, ?string $state) {
    $tenant = Fx::tenant();

    expect(Fx::sqlState(fn () => Fx::project($tenant, Fx::workspace($tenant), 'P', $status, $before)))->toBe($state);
})->with([
    'planned' => ['PLANNED', null, null],
    'active' => ['ACTIVE', null, null],
    'on hold' => ['ON_HOLD', null, null],
    'completed' => ['COMPLETED', null, null],
    'archived from active' => ['ARCHIVED', 'ACTIVE', null],
    'archived from planned' => ['ARCHIVED', 'PLANNED', null],
    'archived from on hold' => ['ARCHIVED', 'ON_HOLD', null],
    'archived from completed' => ['ARCHIVED', 'COMPLETED', null],
    'unknown status' => ['DONE', null, CHECK_VIOLATION],
    'lower case status' => ['active', null, CHECK_VIOLATION],
    'archived with nothing to go back to' => ['ARCHIVED', null, CHECK_VIOLATION],
    'archived going back to archived' => ['ARCHIVED', 'ARCHIVED', CHECK_VIOLATION],
    'archived going back to an unknown status' => ['ARCHIVED', 'DONE', CHECK_VIOLATION],
    'active with a status to go back to' => ['ACTIVE', 'PLANNED', CHECK_VIOLATION],
    'planned with a status to go back to' => ['PLANNED', 'ACTIVE', CHECK_VIOLATION],
])->group('db');

it('starts a project as PLANNED, with nothing to go back to', function () {
    $tenant = Fx::tenant();
    $id = (string) Str::uuid();
    Fx::db()->table('projects')->insert(['id' => $id, 'tenant_id' => $tenant, 'workspace_id' => Fx::workspace($tenant), 'code' => 'P', 'name' => 'P']);

    $row = Fx::db()->table('projects')->where('id', $id)->sole();
    expect($row->status)->toBe('PLANNED')->and($row->status_before_archive)->toBeNull();
})->group('db');

it('accepts only the three roles of a project member', function () {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant));

    foreach (['MANAGER', 'MEMBER', 'VIEWER'] as $role) {
        expect(Fx::sqlState(fn () => Fx::projectMember($tenant, $project, Fx::membership($tenant, Fx::user()), $role)))->toBeNull($role);
    }
    foreach (['OWNER', 'manager', ''] as $role) {
        expect(Fx::sqlState(fn () => Fx::projectMember($tenant, $project, Fx::membership($tenant, Fx::user()), $role)))->toBe(CHECK_VIOLATION, "role '{$role}'");
    }
})->group('db');

it('does not delete a workspace that still holds a project, even an archived or soft-deleted one', function (string $status, ?string $before, bool $softDeleted) {
    $tenant = Fx::tenant();
    $workspace = Fx::workspace($tenant);
    $project = Fx::project($tenant, $workspace, 'P', $status, $before);
    if ($softDeleted) {
        Fx::db()->table('projects')->where('id', $project)->update(['deleted_at' => now()]);
    }

    // ON DELETE RESTRICT answers with its own code, checked at once rather than at the end of the statement.
    expect(Fx::sqlState(fn () => Fx::db()->table('workspaces')->where('id', $workspace)->delete()))->toBe(RESTRICT_VIOLATION);

    // Once the project row is gone, the workspace can go.
    Fx::db()->table('projects')->where('id', $project)->delete();
    expect(Fx::sqlState(fn () => Fx::db()->table('workspaces')->where('id', $workspace)->delete()))->toBeNull();
})->with([
    'active' => ['ACTIVE', null, false],
    'archived' => ['ARCHIVED', 'ACTIVE', false],
    'soft-deleted' => ['PLANNED', null, true],
])->group('db');

it('removes the members with their project and with their tenant membership, and keeps them when only soft-deleted', function () {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant));
    $kept = Fx::membership($tenant, Fx::user());
    $gone = Fx::membership($tenant, Fx::user());
    Fx::projectMember($tenant, $project, $kept);
    Fx::projectMember($tenant, $project, $gone);

    Fx::db()->table('projects')->where('id', $project)->update(['deleted_at' => now()]);
    Fx::db()->table('tenant_users')->where('id', $gone)->update(['deleted_at' => now()]);
    expect(Fx::db()->table('project_members')->where('project_id', $project)->count())->toBe(2);

    Fx::db()->table('tenant_users')->where('id', $gone)->delete();
    expect(Fx::db()->table('project_members')->where('project_id', $project)->pluck('tenant_user_id')->all())->toBe([$kept]);

    Fx::db()->table('projects')->where('id', $project)->delete();
    expect(Fx::db()->table('project_members')->count())->toBe(0);
})->group('db');

it('holds a subtask, and a label on a task, to the project of the task', function () {
    $tenant = Fx::tenant();
    $workspace = Fx::workspace($tenant);
    $one = Fx::project($tenant, $workspace, 'ONE');
    $two = Fx::project($tenant, $workspace, 'TWO');
    $parent = Fx::task($tenant, $one);
    $task = Fx::task($tenant, $two);

    // A parent in another project of the same tenant: the foreign key names the project, so it fails.
    expect(Fx::sqlState(fn () => Fx::task($tenant, $two, ['parent_task_id' => $parent])))->toBe(FOREIGN_KEY_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::task($tenant, $one, ['parent_task_id' => $parent])))->toBeNull();

    // A label of another project, or the right label filed under the wrong project.
    $labelOfOne = Fx::projectLabel($tenant, $one);
    expect(Fx::sqlState(fn () => Fx::taskLabel($tenant, $two, $task, $labelOfOne)))->toBe(FOREIGN_KEY_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::taskLabel($tenant, $one, $task, $labelOfOne)))->toBe(FOREIGN_KEY_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::taskLabel($tenant, $two, $task, Fx::projectLabel($tenant, $two))))->toBeNull();
})->group('db');

it('numbers tasks once in a project, refuses a task as its own parent, and keeps label names unique in a project', function () {
    $tenant = Fx::tenant();
    $workspace = Fx::workspace($tenant);
    $one = Fx::project($tenant, $workspace, 'ONE');
    $two = Fx::project($tenant, $workspace, 'TWO');

    $first = Fx::task($tenant, $one, ['number' => 1]);
    expect(Fx::sqlState(fn () => Fx::task($tenant, $one, ['number' => 1])))->toBe(UNIQUE_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::task($tenant, $two, ['number' => 1])))->toBeNull();
    // A soft-deleted task keeps its number: it is never given again.
    Fx::db()->table('tasks')->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::task($tenant, $one, ['number' => 1])))->toBe(UNIQUE_VIOLATION);

    expect(Fx::sqlState(fn () => Fx::db()->table('tasks')->where('id', $first)->update(['parent_task_id' => $first])))->toBe(CHECK_VIOLATION);

    Fx::projectLabel($tenant, $one, 'Bug');
    expect(Fx::sqlState(fn () => Fx::projectLabel($tenant, $one, 'BUG')))->toBe(UNIQUE_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::projectLabel($tenant, $two, 'bug')))->toBeNull();
})->group('db');

it('accepts only the statuses, priorities, numbers and colors it knows', function (Closure $write, ?string $state) {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant));

    expect(Fx::sqlState(fn () => $write($tenant, $project)))->toBe($state);
})->with([
    'each status' => [function (string $t, string $p) {
        foreach (['TODO', 'IN_PROGRESS', 'IN_REVIEW', 'DONE', 'CANCELLED'] as $s) {
            Fx::task($t, $p, ['status' => $s]);
        }
    }, null],
    'each priority' => [function (string $t, string $p) {
        foreach (['LOW', 'MEDIUM', 'HIGH', 'URGENT'] as $s) {
            Fx::task($t, $p, ['priority' => $s]);
        }
    }, null],
    'unknown status' => [fn (string $t, string $p) => Fx::task($t, $p, ['status' => 'ARCHIVED']), CHECK_VIOLATION],
    'lower-case status' => [fn (string $t, string $p) => Fx::task($t, $p, ['status' => 'todo']), CHECK_VIOLATION],
    'unknown priority' => [fn (string $t, string $p) => Fx::task($t, $p, ['priority' => 'CRITICAL']), CHECK_VIOLATION],
    'number zero' => [fn (string $t, string $p) => Fx::task($t, $p, ['number' => 0]), CHECK_VIOLATION],
    'upper-case color' => [fn (string $t, string $p) => Fx::projectLabel($t, $p, 'a', '#A1B2C3'), null],
    'lower-case color' => [fn (string $t, string $p) => Fx::projectLabel($t, $p, 'a', '#a1b2c3'), CHECK_VIOLATION],
    'color without #' => [fn (string $t, string $p) => Fx::projectLabel($t, $p, 'a', 'A1B2C3'), CHECK_VIOLATION],
    'short color' => [fn (string $t, string $p) => Fx::projectLabel($t, $p, 'a', '#FFF'), CHECK_VIOLATION],
    'next task number zero' => [fn (string $t, string $p) => Fx::db()->table('projects')->where('id', $p)->update(['next_task_number' => 0]), CHECK_VIOLATION],
])->group('db');

it('starts a task as TODO and MEDIUM, and a project at task number 1', function () {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant));
    $task = Fx::task($tenant, $project);

    $row = Fx::db()->table('tasks')->where('id', $task)->sole();
    expect($row->status)->toBe('TODO')
        ->and($row->priority)->toBe('MEDIUM')
        ->and($row->due_date)->toBeNull()
        ->and((int) Fx::db()->table('projects')->where('id', $project)->value('next_task_number'))->toBe(1);
})->group('db');

it('clears only the assignee when their tenant membership goes, and keeps a parent that still has subtasks', function () {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant));
    $member = Fx::membership($tenant, Fx::user());
    $parent = Fx::task($tenant, $project, ['assignee_tenant_user_id' => $member]);
    $child = Fx::task($tenant, $project, ['parent_task_id' => $parent]);

    Fx::db()->table('tenant_users')->where('id', $member)->delete();
    $row = Fx::db()->table('tasks')->where('id', $parent)->sole();
    expect($row->assignee_tenant_user_id)->toBeNull()->and($row->tenant_id)->toBe($tenant);

    expect(Fx::sqlState(fn () => Fx::db()->table('tasks')->where('id', $parent)->delete()))->toBe(FOREIGN_KEY_VIOLATION);
    Fx::db()->table('tasks')->where('id', $child)->delete();
    expect(Fx::sqlState(fn () => Fx::db()->table('tasks')->where('id', $parent)->delete()))->toBeNull();
})->group('db');

it('removes the tasks, the labels and the labels on tasks with their project', function () {
    $tenant = Fx::tenant();
    $project = Fx::project($tenant, Fx::workspace($tenant));
    $parent = Fx::task($tenant, $project);
    $child = Fx::task($tenant, $project, ['parent_task_id' => $parent]);
    $label = Fx::projectLabel($tenant, $project);
    Fx::taskLabel($tenant, $project, $child, $label);

    // A label that goes takes its place on tasks with it.
    Fx::db()->table('project_labels')->where('id', $label)->delete();
    expect(Fx::db()->table('task_labels')->count())->toBe(0);
    Fx::taskLabel($tenant, $project, $child, Fx::projectLabel($tenant, $project));

    Fx::db()->table('projects')->where('id', $project)->delete();
    foreach (['tasks', 'project_labels', 'task_labels'] as $table) {
        expect(Fx::db()->table($table)->where('tenant_id', $tenant)->count())->toBe(0, $table);
    }
})->group('db');

it('refuses a team without a department', function () {
    expect(Fx::sqlState(fn () => Fx::db()->table('teams')->insert(['id' => (string) Str::uuid(), 'tenant_id' => Fx::tenant(), 'department_id' => null, 'name' => 'x'])))->toBe('23502');
})->group('db');

it('keeps the level of a position between 1 and 99, and lets an employee have none', function () {
    $tenant = Fx::tenant();

    foreach ([0, 100, -1] as $level) {
        expect(Fx::sqlState(fn () => Fx::position($tenant, 'L'.$level, $level)))->toBe(CHECK_VIOLATION, "level {$level}");
    }
    foreach ([1, 99] as $level) {
        expect(Fx::sqlState(fn () => Fx::position($tenant, 'L'.$level, $level)))->toBeNull("level {$level}");
    }

    // position_id is optional: an employee without one is a normal row.
    expect(Fx::sqlState(fn () => Fx::employee($tenant, 'E-none')))->toBeNull()
        ->and(Fx::db()->table('employees')->where('employee_code', 'E-none')->value('position_id'))->toBeNull();
})->group('db');

it('allows a user to be re-invited to a tenant after the membership was soft-deleted', function () {
    $tenant = Fx::tenant();
    $user = Fx::user();

    $membership = Fx::membership($tenant, $user, 'ACTIVE');
    expect(Fx::sqlState(fn () => Fx::membership($tenant, $user, 'INVITED')))->toBe(UNIQUE_VIOLATION);

    Fx::db()->table('tenant_users')->where('id', $membership)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::membership($tenant, $user, 'INVITED')))->toBeNull();
})->group('db');

it('rejects values outside the allowed status and scope lists', function (string $name, Closure $insertInvalid, Closure $insertValid) {
    expect(Fx::sqlState($insertValid))->toBeNull($name.' (valid)')
        ->and(Fx::sqlState($insertInvalid))->toBe(CHECK_VIOLATION, $name);
})->with([
    'tenants.status' => [
        'tenants.status',
        fn () => Fx::tenant('DELETED'),
        fn () => Fx::tenant('SUSPENDED'),
    ],
    'users.status' => [
        'users.status',
        fn () => Fx::user('ADMIN'),
        fn () => Fx::user('BLOCKED'),
    ],
    'employees.status' => [
        'employees.status',
        fn () => Fx::db()->table('employees')->insert(['id' => (string) Str::uuid(), 'tenant_id' => Fx::tenant(), 'employee_code' => 'X', 'full_name' => 'x', 'email' => 'x@example.test', 'status' => 'PROBATION']),
        fn () => Fx::db()->table('employees')->insert(['id' => (string) Str::uuid(), 'tenant_id' => Fx::tenant(), 'employee_code' => 'X', 'full_name' => 'x', 'email' => 'x@example.test', 'status' => 'TERMINATED']),
    ],
    'tenant_users.status' => [
        'tenant_users.status',
        fn () => Fx::membership(Fx::tenant(), Fx::user(), 'ENABLED'),
        fn () => Fx::membership(Fx::tenant(), Fx::user(), 'SUSPENDED'),
    ],
    'role_permissions.data_scope' => [
        'role_permissions.data_scope',
        function () {
            $t = Fx::tenant();
            Fx::db()->table('role_permissions')->insert(['tenant_id' => $t, 'role_id' => Fx::role($t), 'permission_id' => Fx::permission(), 'data_scope' => 'GALAXY']);
        },
        function () {
            $t = Fx::tenant();
            Fx::db()->table('role_permissions')->insert(['tenant_id' => $t, 'role_id' => Fx::role($t), 'permission_id' => Fx::permission(), 'data_scope' => 'PARTICIPANT']);
        },
    ],
])->group('db');

it('removes a tenant together with everything it owns', function () {
    $tenant = Fx::tenant();
    $department = Fx::department($tenant);
    $employee = Fx::employee($tenant, 'E-1', $department, Fx::position($tenant));
    Fx::teamMember($tenant, Fx::team($tenant, $department), $employee);
    Fx::role($tenant);
    // A workspace that holds a project: the project's own foreign key must not stop the tenant from going.
    $member = Fx::membership($tenant, Fx::user());
    $workspace = Fx::workspace($tenant);
    Fx::workspaceMember($tenant, $workspace, $member, 'OWNER');
    $project = Fx::project($tenant, $workspace);
    Fx::projectMember($tenant, $project, $member, 'MANAGER');
    $task = Fx::task($tenant, $project, ['assignee_tenant_user_id' => $member]);
    Fx::task($tenant, $project, ['parent_task_id' => $task]);
    Fx::taskLabel($tenant, $project, $task, Fx::projectLabel($tenant, $project));
    $comment = Fx::comment($tenant, $project, ['task_id' => $task]);
    Fx::commentMention($tenant, Fx::comment($tenant, $project, ['task_id' => $task, 'parent_comment_id' => $comment]), $member);
    Fx::activity($tenant, $project, ['task_id' => $task, 'batch_id' => Fx::activity($tenant, $project)]);
    Fx::attachment($tenant, $project, ['task_id' => $task, 'comment_id' => $comment]);
    Fx::notification($tenant, $member, $project, ['type' => 'comment_mentioned', 'task_id' => $task, 'comment_id' => $comment]);
    Fx::notificationPreference($tenant, $member);

    Fx::db()->table('tenants')->where('id', $tenant)->delete();

    foreach (['departments', 'positions', 'employees', 'teams', 'team_members', 'roles', 'workspaces', 'workspace_members', 'projects', 'project_members', 'project_columns', 'sprints', 'tasks', 'sprint_task_events', 'project_labels', 'task_labels', 'comments', 'comment_mentions', 'activities', 'attachments', 'notifications', 'notification_preferences'] as $table) {
        expect(Fx::db()->table($table)->where('tenant_id', $tenant)->count())->toBe(0, $table);
    }
})->group('db');
