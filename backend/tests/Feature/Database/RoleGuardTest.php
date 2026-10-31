<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\RoleInspector;

// Roles and privileges: docs/database/provisioning.md (task P1-02). These tests need the provisioned PostgreSQL
// (scripts/provision-db.ps1 locally, scripts/provision-db.sh in CI).

/** True when PostgreSQL refuses with SQLSTATE 42501 (insufficient privilege); the message text varies by statement. */
function isDenied(Closure $statement): bool
{
    try {
        $statement();
    } catch (QueryException $e) {
        return $e->getCode() === '42501';
    }

    return false;
}

/** Run $test against a throwaway table created by nexus_owner, then drop it whatever happens. */
function withProbeTable(Closure $test): void
{
    $owner = DB::connection('pgsql_migrate');
    $owner->statement('drop table if exists p102_probe');
    $owner->statement('create table p102_probe (id int primary key, name text)');

    try {
        $test();
    } finally {
        $owner->statement('drop table if exists p102_probe');
    }
}

it('runs the application as a plain role (not superuser, owner or BYPASSRLS)', function () {
    expect(RoleInspector::currentRole('pgsql'))->toBe('nexus_app')
        ->and(RoleInspector::violations('pgsql'))->toBe([]);
})->group('db', 'sec');

it('flags the migration role as an owner, so the guard would catch a mistaken connection', function () {
    expect(RoleInspector::currentRole('pgsql_migrate'))->toBe('nexus_owner')
        ->and(RoleInspector::violations('pgsql_migrate'))->toContain('owns the database', 'owns schema public');
})->group('db', 'sec');

it('flags the admin role as BYPASSRLS, so it is never mistaken for the application role', function () {
    expect(RoleInspector::currentRole('pgsql_admin'))->toBe('nexus_rls_bypass')
        ->and(RoleInspector::violations('pgsql_admin'))->toContain('BYPASSRLS');
})->group('db', 'sec');

it('lets the application role read and write rows but not change the schema', function () {
    withProbeTable(function () {
        $app = DB::connection('pgsql');

        $app->table('p102_probe')->insert(['id' => 1, 'name' => 'a']);
        $app->table('p102_probe')->where('id', 1)->update(['name' => 'b']);
        expect($app->table('p102_probe')->where('id', 1)->value('name'))->toBe('b');
        $app->table('p102_probe')->where('id', 1)->delete();

        foreach ([
            'drop table p102_probe',
            'alter table p102_probe add column extra int',
            'alter table p102_probe disable row level security',
            'alter table p102_probe no force row level security',
            'truncate p102_probe',
            'create table p102_denied (id int)',
        ] as $statement) {
            expect(isDenied(fn () => $app->statement($statement)))->toBeTrue($statement);
        }
    });
})->group('db', 'sec');

it('does not let the application role execute functions until they are granted explicitly', function () {
    $owner = DB::connection('pgsql_migrate');
    $owner->statement('create or replace function p102_probe_fn() returns int language sql as \'select 1\'');

    try {
        $app = DB::connection('pgsql');

        expect(isDenied(fn () => $app->selectOne('select p102_probe_fn() as v')))->toBeTrue();

        $owner->statement('grant execute on function p102_probe_fn() to nexus_app');

        expect($app->selectOne('select p102_probe_fn() as v')->v)->toBe(1);
    } finally {
        $owner->statement('drop function if exists p102_probe_fn()');
    }
})->group('db', 'sec');

it('lets nexus_owner hand function ownership to nexus_rls_bypass (needed for list_user_tenants)', function () {
    $owner = DB::connection('pgsql_migrate');
    $owner->statement('create or replace function p102_owned_fn() returns int language sql as \'select 1\'');

    try {
        $owner->statement('alter function p102_owned_fn() owner to nexus_rls_bypass');

        $newOwner = $owner->selectOne(
            "select pg_get_userbyid(proowner) as owner from pg_proc where proname = 'p102_owned_fn'"
        )->owner;

        expect($newOwner)->toBe('nexus_rls_bypass');
    } finally {
        // After the hand-over only the new owner may drop it.
        DB::connection('pgsql_admin')->statement('drop function if exists p102_owned_fn()');
        $owner->statement('drop function if exists p102_owned_fn()');
    }
})->group('db');
