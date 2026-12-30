<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-03: row-level security as seen by the application role. Rows are seeded by the BYPASSRLS connection;
// nexus_app reads them back with and without a tenant context. Rules: docs/security/tenant-isolation.md.

const TENANT_TABLES = ['departments', 'positions', 'employees', 'teams', 'team_members', 'workspaces', 'workspace_members', 'projects', 'project_members', 'project_columns', 'sprints', 'tasks', 'sprint_task_events', 'project_labels', 'task_labels', 'comments', 'comment_mentions', 'activities', 'attachments', 'realtime_channel_keys', 'notifications', 'notification_preferences', 'invitations', 'invitation_roles', 'import_jobs', 'tenant_users', 'roles', 'role_permissions', 'user_roles', 'personal_access_tokens'];

/**
 * One row in every tenant table for $tenantId.
 */
function seedTenantRows(string $tenantId): void
{
    $department = Fx::department($tenantId);
    $employee = Fx::employee($tenantId, 'E-1', $department, Fx::position($tenantId));
    $role = Fx::role($tenantId);
    $user = Fx::user();

    Fx::teamMember($tenantId, Fx::team($tenantId, $department), $employee);
    $membership = Fx::membership($tenantId, $user, 'ACTIVE', $employee);
    $workspace = Fx::workspace($tenantId);
    Fx::workspaceMember($tenantId, $workspace, $membership);
    $project = Fx::project($tenantId, $workspace);
    Fx::projectMember($tenantId, $project, $membership);
    $sprint = Fx::sprint($tenantId, $project);
    $task = Fx::task($tenantId, $project, ['assignee_tenant_user_id' => $membership, 'sprint_id' => $sprint]);
    Fx::sprintTaskEvent($tenantId, $project, $sprint, $task);
    Fx::taskLabel($tenantId, $project, $task, Fx::projectLabel($tenantId, $project));
    Fx::commentMention($tenantId, Fx::comment($tenantId, $project, ['task_id' => $task]), $membership);
    Fx::activity($tenantId, $project, ['task_id' => $task]);
    Fx::attachment($tenantId, $project, ['task_id' => $task]);
    Fx::channelKey($tenantId);
    Fx::notification($tenantId, $membership, $project, ['task_id' => $task]);
    Fx::notificationPreference($tenantId, $membership);
    $invitation = Fx::invitation($tenantId, $membership);
    Fx::invitationRole($tenantId, $invitation, $role);
    Fx::importJob($tenantId);
    Fx::db()->table('role_permissions')->insert(['tenant_id' => $tenantId, 'role_id' => $role, 'permission_id' => Fx::permission()]);
    Fx::db()->table('user_roles')->insert(['tenant_id' => $tenantId, 'user_id' => $user, 'role_id' => $role]);
    Fx::integrationToken($tenantId);
}

it('enables and forces row-level security, with a policy, on every table that has a tenant_id', function () {
    $db = DB::connection('pgsql_migrate');
    $tenantTables = array_map(fn ($r) => $r->t, $db->select("select table_name as t from information_schema.columns where table_schema = 'public' and column_name = 'tenant_id' order by 1"));

    // audit_logs has its own policies (read and write apart, append-only): tests/Schema/AuditLogTest.php.
    expect($tenantTables)->toEqualCanonicalizing([...TENANT_TABLES, 'audit_logs']);

    foreach ($tenantTables as $table) {
        $flags = $db->selectOne('select relrowsecurity as on, relforcerowsecurity as forced from pg_class where oid = ?::regclass', [$table]);
        $policies = $db->selectOne('select count(*) as n from pg_policies where schemaname = \'public\' and tablename = ?', [$table])->n;

        expect([$table, (bool) $flags->on, (bool) $flags->forced, $policies > 0])->toBe([$table, true, true, true]);
    }
})->group('db', 'rls', 'sec');

it('leaves the global tables without row-level security', function () {
    $flags = DB::connection('pgsql_migrate')->select("select relname, relrowsecurity as on from pg_class where relnamespace = 'public'::regnamespace and relname in ('tenants', 'users', 'permissions')");

    expect(array_map(fn ($r) => [$r->relname, (bool) $r->on], $flags))->toEqualCanonicalizing([['tenants', false], ['users', false], ['permissions', false]]);
})->group('db', 'rls');

it('shows no rows at all when no tenant context is set', function () {
    seedTenantRows(Fx::tenant());

    foreach (TENANT_TABLES as $table) {
        expect(DB::connection('pgsql')->table($table)->count())->toBe(0, $table);
    }
})->group('db', 'rls', 'sec');

it('shows only the rows of the current tenant', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    seedTenantRows($a);
    seedTenantRows($b);

    Fx::asTenant($a, function (ConnectionInterface $db) use ($a) {
        foreach (TENANT_TABLES as $table) {
            // A project comes with its five default columns.
            $rows = $table === 'project_columns' ? 5 : 1;
            expect($db->table($table)->count())->toBe($rows, $table)
                ->and($db->table($table)->pluck('tenant_id')->unique()->values()->all())->toBe([$a], $table);
        }
    });
})->group('db', 'rls', 'sec');

it('blocks writing a row for another tenant and hides other tenants rows from update and delete', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    seedTenantRows($b);

    Fx::asTenant($a, function (ConnectionInterface $db) use ($a, $b) {
        $insertForB = fn () => $db->table('departments')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $b, 'name' => 'x', 'code' => 'X']);
        // Savepoints keep the transaction usable after each expected failure.
        expect(Fx::sqlState(fn () => $db->transaction($insertForB)))->toBe('42501');

        // B's department is invisible: nothing to update or delete.
        expect($db->table('departments')->where('tenant_id', $b)->update(['name' => 'hacked']))->toBe(0)
            ->and($db->table('departments')->where('tenant_id', $b)->delete())->toBe(0);

        // An own row cannot be moved to another tenant.
        $own = (string) Str::uuid();
        $db->table('departments')->insert(['id' => $own, 'tenant_id' => $a, 'name' => 'own', 'code' => 'OWN']);
        expect(Fx::sqlState(fn () => $db->transaction(fn () => $db->table('departments')->where('id', $own)->update(['tenant_id' => $b]))))->toBe('42501');
    });

    expect(Fx::db()->table('departments')->where('tenant_id', $b)->value('name'))->toBe('Dept ENG');
})->group('db', 'rls', 'sec');

it('does not keep the tenant context after the transaction ends', function () {
    $a = Fx::tenant();
    seedTenantRows($a);

    Fx::asTenant($a, fn (ConnectionInterface $db) => expect($db->table('departments')->count())->toBe(1));

    // Same connection, next statement: the transaction-local setting is gone.
    expect(DB::connection('pgsql')->table('departments')->count())->toBe(0);
})->group('db', 'rls', 'sec');

it('treats an empty context as no context and fails on a malformed one instead of leaking', function () {
    seedTenantRows(Fx::tenant());

    DB::connection('pgsql')->transaction(function (ConnectionInterface $db) {
        $db->statement("select set_config('app.current_tenant_id', '', true)");
        expect($db->table('departments')->count())->toBe(0);
    });

    $state = Fx::sqlState(fn () => DB::connection('pgsql')->transaction(function (ConnectionInterface $db) {
        $db->statement("select set_config('app.current_tenant_id', 'not-a-uuid', true)");
        $db->table('departments')->count();
    }));

    expect($state)->toBe('22P02');
})->group('db', 'rls', 'sec');

it('binds the table owner too (FORCE), and lets only the BYPASSRLS role see everything', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    seedTenantRows($a);
    seedTenantRows($b);

    // nexus_owner owns the tables but is still subject to the policy.
    expect(DB::connection('pgsql_migrate')->table('departments')->count())->toBe(0);
    expect(Fx::asTenant($a, fn (ConnectionInterface $db) => $db->table('departments')->count(), 'pgsql_migrate'))->toBe(1);

    // nexus_rls_bypass (super-admin) is not.
    expect(Fx::db()->table('departments')->count())->toBe(2);
})->group('db', 'rls', 'sec');
