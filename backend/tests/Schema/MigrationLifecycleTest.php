<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Task P1-03: the migration must build, tear down and rebuild the schema cleanly. Every test here already starts
// from migrate:fresh (see Tests\Concerns\MigratesSchema), so a second run is a repeat.

$tables = ['tenants', 'users', 'departments', 'positions', 'employees', 'teams', 'team_members', 'workspaces', 'workspace_members', 'projects', 'project_members', 'project_columns', 'sprints', 'tasks', 'sprint_task_events', 'project_labels', 'task_labels', 'comments', 'comment_mentions', 'activities', 'attachments', 'realtime_channel_keys', 'notifications', 'notification_preferences', 'invitations', 'invitation_roles', 'import_jobs', 'tenant_users', 'roles', 'permissions', 'role_permissions', 'user_roles'];

function functionExists(string $name): bool
{
    return DB::connection('pgsql_admin')->selectOne('select count(*) as n from pg_proc where proname = ?', [$name])->n > 0;
}

it('builds every table and the login helper function', function () use ($tables) {
    foreach ($tables as $table) {
        expect(Schema::connection('pgsql_migrate')->hasTable($table))->toBeTrue($table);
    }

    expect(functionExists('list_user_tenants'))->toBeTrue();
})->group('db');

it('keeps Laravel bookkeeping out of reach of the application roles', function () {
    $privilege = fn (string $role) => DB::connection('pgsql_migrate')->selectOne("select has_table_privilege(?, 'migrations', 'SELECT, INSERT, UPDATE, DELETE') as any_privilege", [$role])->any_privilege;

    expect((bool) $privilege('nexus_app'))->toBeFalse()
        ->and((bool) $privilege('nexus_rls_bypass'))->toBeFalse();
})->group('db', 'sec');

it('can run migrate:fresh again and again', function () {
    foreach ([1, 2, 3] as $run) {
        expect(Artisan::call('migrate:fresh', ['--database' => 'pgsql_migrate', '--force' => true]))->toBe(0, "run $run");
    }

    expect(functionExists('list_user_tenants'))->toBeTrue();
})->group('db');

it('rolls back cleanly (tables and function gone) and migrates again', function () use ($tables) {
    expect(Artisan::call('migrate:rollback', ['--database' => 'pgsql_migrate', '--force' => true]))->toBe(0);

    foreach ($tables as $table) {
        expect(Schema::connection('pgsql_migrate')->hasTable($table))->toBeFalse($table);
    }

    expect(functionExists('list_user_tenants'))->toBeFalse()
        ->and(functionExists('find_invitation_by_token'))->toBeFalse()
        ->and(Schema::connection('pgsql_migrate')->hasColumn('users', 'password_set_at'))->toBeFalse();

    expect(Artisan::call('migrate', ['--database' => 'pgsql_migrate', '--force' => true]))->toBe(0)
        ->and(functionExists('list_user_tenants'))->toBeTrue()
        ->and(functionExists('find_invitation_by_token'))->toBeTrue()
        ->and(Schema::connection('pgsql_migrate')->hasColumn('users', 'password_set_at'))->toBeTrue();
})->group('db');
