<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;

// docker/postgres/provision-roles.sql runs again on a database in use (scripts/dev-up.ps1 does it on every start, an
// operator to change a password). It must leave alone what the migrations took away from the application roles.

/** Runs the part of the script that belongs inside the application database, up to PgBouncer's own schema. */
function provisionAgain(): void
{
    $sql = str_replace("\r\n", "\n", (string) file_get_contents(base_path('../docker/postgres/provision-roles.sql')));
    if (preg_match('/^\\\\connect :"dbname"\n(.+?)^-- 4\. PgBouncer/ms', $sql, $match) !== 1) {
        throw new RuntimeException('provision-roles.sql no longer has the part this test runs.');
    }

    DB::connection('pgsql_migrate')->getPdo()->exec($match[1]);
}

/**
 * Who holds what on every table and sequence, one line for each privilege.
 *
 * @return list<string>
 */
function heldPrivileges(): array
{
    return array_column(DB::connection('pgsql_migrate')->select(<<<'SQL'
        select c.relname || ' ' || pg_get_userbyid(a.grantee) || ' ' || a.privilege_type as held
        from pg_class c, aclexplode(c.relacl) a
        where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'p', 'v', 'm', 'S')
        order by 1
        SQL), 'held');
}

it('gives back nothing the migrations revoked when the roles are provisioned again', function () {
    $before = heldPrivileges();
    expect($before)->toContain('permissions nexus_app SELECT', 'sprint_task_events nexus_app INSERT')
        ->and(in_array('permissions nexus_app UPDATE', $before, true))->toBeFalse();

    provisionAgain();

    $after = heldPrivileges();
    expect(array_values(array_diff($after, $before)))->toBe([])
        ->and(array_values(array_diff($before, $after)))->toBe([]);

    // The rights as the application meets them, not only as the catalog lists them.
    foreach (['delete from permissions', 'delete from platform_admins', 'delete from sprint_task_events', 'delete from activities', 'select * from failed_jobs', 'select * from migrations'] as $statement) {
        expect(Fx::sqlState(fn () => DB::connection('pgsql')->statement($statement)))->toBe('42501', $statement);
    }
})->group('db', 'sec');

it('still gives the application roles the rows of a table made afterwards', function () {
    provisionAgain();
    $owner = DB::connection('pgsql_migrate');
    $owner->statement('create table provisioning_probe (id bigserial primary key)');

    try {
        $held = array_values(array_filter(heldPrivileges(), fn (string $line) => str_starts_with($line, 'provisioning_probe') && ! str_contains($line, 'nexus_owner')));
        $expected = [];
        foreach (['nexus_app', 'nexus_rls_bypass'] as $role) {
            foreach (['DELETE', 'INSERT', 'SELECT', 'UPDATE'] as $privilege) {
                $expected[] = "provisioning_probe {$role} {$privilege}";
            }
            $expected[] = "provisioning_probe_id_seq {$role} SELECT";
            $expected[] = "provisioning_probe_id_seq {$role} USAGE";
        }
        expect($held)->toEqualCanonicalizing($expected);
    } finally {
        $owner->statement('drop table provisioning_probe');
    }
})->group('db', 'sec');
